<?php

namespace App\Services\Shoots;

use App\Jobs\IngestIguideThreeDArchive;
use App\Models\Shoot;
use App\Models\ShootFile;
use App\Models\ShootThreeDPlanArchive;
use App\Services\IguideService;
use App\Services\Scanning\ClamAvClient;
use App\Support\LockedWrite;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class IguideThreeDArchive
{
    public function __construct(private ClamAvClient $scanner) {}

    /** Record only the paired, authenticated iGUIDE provider document and summary. */
    public function observe(Shoot $shoot, array $provider, ?string $eventRevision = null): void
    {
        $shootId = (int) $shoot->id;
        if ($shootId === ReviewedThreeDPlan::SHOOT_ID || ! app(ThreeDPlanSources::class)->enabledFor($shootId) || $shoot->isImportDraft()
            || $shoot->relationLoaded('tourUnit') || $shoot->units()->exists() || ! $shoot->hasIguideEligibleService()) {
            return;
        }

        $property = $provider['property_id'] ?? null;
        $view = $provider['default_view_id'] ?? null;
        $url = $this->documentUrl($provider['svg_zip_url'] ?? null, $provider['iguide_alias'] ?? null);
        $summary = $this->normalizeSummary($provider['summary'] ?? null);
        $state = data_get($provider, 'delivery_readiness.state');
        if (! $url || ! $summary || ! is_string($property) || $property === '' || strlen($property) > 100
            || ($view !== null && (! is_string($view) || strlen($view) > 100))
            || $state === 'not_ready' || ($eventRevision !== null && $state !== 'ready')) {
            return;
        }

        $selection = LockedWrite::run(fn () => DB::transaction(function () use ($shootId, $property, $view, $url, $summary, $eventRevision) {
            $current = Shoot::query()->lockForUpdate()->find($shootId);
            if (! $current || ! $this->sameView($current, $property, $view)) {
                return null;
            }
            $serviceId = $this->serviceId($current);
            $fingerprint = hash('sha256', json_encode([$property, $view, $serviceId, $url, $summary], JSON_THROW_ON_ERROR));
            $archive = ShootThreeDPlanArchive::query()->lockForUpdate()->find($shootId);
            $revision = $eventRevision !== null
                ? hash('sha256', $fingerprint.'|'.$eventRevision)
                : (($archive?->fingerprint === $fingerprint) ? $archive->revision : $fingerprint);

            if ($archive?->revision === $revision) {
                return $archive->archive_sha256 ? null : [$revision, null];
            }
            $retired = $archive ? $this->objectKey($archive) : null;
            $archive ??= new ShootThreeDPlanArchive(['shoot_id' => $shootId]);
            $archive->fill([
                'shoot_service_id' => $serviceId,
                'property_id' => $property,
                'view_id' => $view,
                'url' => $url,
                'fingerprint' => $fingerprint,
                'revision' => $revision,
                'summary' => $summary,
                'archive_sha256' => null,
            ])->save();

            return [$revision, $retired];
        }), 'iguide.3d-archive.observe');

        if ($selection) {
            [$revision, $retired] = $selection;
            if ($retired) {
                DB::afterCommit(fn () => $this->delete($retired));
                app(GeneratedThreeDPlans::class)->refreshAfterCommit($shootId);
            }
            IngestIguideThreeDArchive::dispatch($shootId, $revision)->afterCommit();
        }
    }

    /** @return array{path:string,sha256:string,metadata:array}|null */
    public function current(Shoot $shoot, ShootFile $pdf): ?array
    {
        $archive = ShootThreeDPlanArchive::find($shoot->id);
        $key = $archive ? $this->objectKey($archive) : null;
        if (! $key || ! $this->sameView($shoot, $archive->property_id, $archive->view_id)
            || $archive->shoot_service_id !== ($pdf->shoot_service_id ? (int) $pdf->shoot_service_id : null)) {
            return null;
        }

        return ['path' => $key, 'sha256' => $archive->archive_sha256, 'metadata' => $archive->summary];
    }

    public function ingest(int $shootId, string $revision): void
    {
        if ($shootId === ReviewedThreeDPlan::SHOOT_ID || ! app(ThreeDPlanSources::class)->enabledFor($shootId)) {
            return;
        }
        $archive = ShootThreeDPlanArchive::query()->whereKey($shootId)->where('revision', $revision)->first();
        $shoot = $archive ? Shoot::find($shootId) : null;
        if (! $shoot || $archive->archive_sha256 || ! $this->sameView($shoot, $archive->property_id, $archive->view_id)
            || $this->serviceId($shoot) !== $archive->shoot_service_id || $shoot->isImportDraft()
            || $shoot->units()->exists() || ! $shoot->hasIguideEligibleService()) {
            return;
        }

        $alias = data_get($shoot->iguide_data, 'iguide_alias');
        $url = $this->documentUrl($archive->url, $alias);
        if (! $url || ! ($downloadUrl = $this->authorizedUrl($shoot, $url, $alias))) {
            return;
        }

        $response = Http::connectTimeout(5)->timeout(15)
            ->withOptions(['stream' => true, 'read_timeout' => 5, 'allow_redirects' => false])
            ->get($downloadUrl);
        if (in_array($response->status(), [408, 425, 429], true) || $response->serverError()) {
            throw new RuntimeException('iguide_3d_archive_unavailable');
        }
        if (! $response->successful()) {
            return;
        }

        $limit = (int) config('shoot_3d_plans.max_source_bytes');
        $payload = tmpfile();
        $body = $response->toPsrResponse()->getBody();
        if (! $payload) {
            throw new RuntimeException('iguide_3d_archive_unavailable');
        }
        try {
            $size = 0;
            $hash = hash_init('sha256');
            $deadline = microtime(true) + 15;
            while (! $body->eof()) {
                if (microtime(true) > $deadline) {
                    throw new RuntimeException('iguide_3d_archive_unavailable');
                }
                $chunk = $body->read(65536);
                if ($chunk === '') {
                    break;
                }
                $size += strlen($chunk);
                if ($size > $limit) {
                    return;
                }
                if (fwrite($payload, $chunk) !== strlen($chunk)) {
                    throw new RuntimeException('iguide_3d_archive_unavailable');
                }
                hash_update($hash, $chunk);
            }
            rewind($payload);
            if ($size < 22 || fread($payload, 4) !== "PK\x03\x04") {
                return;
            }
            rewind($payload);
            if (! $this->scanner->scan($payload, 20)->isClean()) {
                return;
            }
            $archive->archive_sha256 = hash_final($hash);
            $key = $this->objectKey($archive);
            rewind($payload);
            if (! $key || ! Storage::disk('shoot_3d_plans')->put($key, $payload)) {
                throw new RuntimeException('iguide_3d_archive_unavailable');
            }

            $saved = LockedWrite::run(fn () => ShootThreeDPlanArchive::query()->whereKey($shootId)
                ->where('revision', $revision)->whereNull('archive_sha256')
                ->update(['archive_sha256' => $archive->archive_sha256]), 'iguide.3d-archive.publish');
            if ($saved) {
                app(GeneratedThreeDPlans::class)->refreshAfterCommit($shootId);
            } elseif (! ShootThreeDPlanArchive::query()->whereKey($shootId)->where('revision', $revision)
                ->where('archive_sha256', $archive->archive_sha256)->exists()) {
                $this->delete($key);
            }
        } finally {
            $body->close();
            fclose($payload);
        }
    }

    private function sameView(Shoot $shoot, string $property, ?string $view): bool
    {
        return (string) $shoot->iguide_property_id === $property
            && data_get($shoot->iguide_data, 'default_view_id') === $view
            && data_get($shoot->iguide_data, 'delivery_readiness.state') !== 'not_ready';
    }

    private function serviceId(Shoot $shoot): ?int
    {
        $value = data_get($shoot->iguide_data, 'service_line_id');

        return is_numeric($value) && data_get($shoot->iguide_data, 'ownership_property_id') === $shoot->iguide_property_id
            ? (int) $value : null;
    }

    private function documentUrl(mixed $value, mixed $alias): ?string
    {
        if (! is_string($value) || strlen($value) > 4500 || ! is_string($alias)
            || ! preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,199}$/D', $alias)) {
            return null;
        }
        $parts = parse_url($value);
        $host = $parts['host'] ?? null;
        $path = $parts['path'] ?? '';
        if (($parts['scheme'] ?? null) !== 'https'
            || ! in_array($host, ['youriguide.com', 'iguidephotos.com', 'iguideradix.com'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || isset($parts['fragment'])
            || ! preg_match('#^/'.preg_quote($alias, '#').'/doc/svg(?:_[a-z]{2,8})?\.zip$#D', $path)) {
            return null;
        }

        return "https://{$host}{$path}";
    }

    private function authorizedUrl(Shoot $shoot, string $url, string $alias): ?string
    {
        $token = data_get($shoot->iguide_data, 'authtoken');
        if (IguideService::accessTokenUsable($token)) {
            return IguideService::withDocumentAccessToken($url, $token);
        }

        // Get asset URLs signs the document directly. Preserve only its documented
        // credential on the same registered route. Never follow a credentialed redirect.
        $signed = data_get($shoot->iguide_data, 'svg_zip_url');
        if ($this->documentUrl($signed, $alias) !== $url
            || ! preg_match('/^authtoken=([A-Za-z0-9._-]{1,4096})$/D', (string) parse_url($signed, PHP_URL_QUERY), $match)
            || ! IguideService::accessTokenUsable($match[1])) {
            return null;
        }

        return $url.'?authtoken='.$match[1];
    }

    private function objectKey(ShootThreeDPlanArchive $archive): ?string
    {
        return is_string($archive->archive_sha256)
            && preg_match('/^[a-f0-9]{64}$/D', $archive->archive_sha256)
            && preg_match('/^[a-f0-9]{64}$/D', $archive->revision)
            ? "{$archive->shoot_id}/inputs/{$archive->revision}-{$archive->archive_sha256}.zip" : null;
    }

    private function delete(string $path): void
    {
        try {
            Storage::disk('shoot_3d_plans')->delete($path);
        } catch (\Throwable) {
            // The artifact is private and no longer referenced. Shoot removal also clears it.
        }
    }

    private function normalizeSummary(mixed $summary): ?array
    {
        $buildings = is_array($summary) ? ($summary['buildings'] ?? null) : null;
        if (! is_array($buildings) || ! array_is_list($buildings) || count($buildings) !== 1
            || ! is_array($buildings[0])) {
            return null;
        }
        $floors = $buildings[0]['floors'] ?? null;
        if (! is_array($floors) || ! array_is_list($floors) || count($floors) < 1 || count($floors) > 24) {
            return null;
        }
        $normalized = [];
        $roomBudget = 1500;
        $segmentBudget = 20_000;
        foreach ($floors as $floor) {
            if (! is_array($floor) || ! $this->positiveId($floor['id'] ?? null)
                || isset($normalized[(int) $floor['id']]) || ! $this->name($floor['name'] ?? null)
                || ! is_array($floor['rooms'] ?? null) || count($floor['rooms']) > 500
                || ($roomBudget -= count($floor['rooms'])) < 0) {
                return null;
            }
            $rooms = [];
            foreach ($floor['rooms'] as $room) {
                if (! is_array($room) || ! $this->positiveId($room['id'] ?? null) || isset($rooms[(int) $room['id']])) {
                    return null;
                }
                $data = ['id' => (int) $room['id']];
                foreach (['type', 'name'] as $label) {
                    if ($value = $this->name($room[$label] ?? null)) {
                        $data[$label] = $value;
                    }
                }
                if ($this->dimension($room['area'] ?? null, 1, 1e12)) {
                    $data['area'] = $room['area'];
                }
                $segments = $room['wallSegments'] ?? [];
                if (is_array($segments) && count($segments) <= 500) {
                    if (($segmentBudget -= count($segments)) < 0) {
                        return null;
                    }
                    foreach ($segments as $segment) {
                        if (is_array($segment) && $this->dimension($segment['height'] ?? null, 1, 100_000)) {
                            $data['wallSegments'][] = ['height' => $segment['height']];
                        }
                    }
                }
                $rooms[$data['id']] = $data;
            }
            $details = [
                'id' => (int) $floor['id'],
                'name' => $this->name($floor['name']),
                'isBelowGrade' => ($floor['isBelowGrade'] ?? false) === true,
                'rooms' => array_values($rooms),
            ];
            if ($this->dimension($floor['finishedArea'] ?? null, 0, 9.2e10)) {
                $details['finishedArea'] = $floor['finishedArea'];
            }
            $normalized[$details['id']] = $details;
        }
        $summary = ['floors' => array_values($normalized)];

        return strlen(json_encode($summary, JSON_THROW_ON_ERROR)) <= 2 * 1024 * 1024 ? $summary : null;
    }

    private function positiveId(mixed $value): bool
    {
        return (is_int($value) || is_string($value)) && preg_match('/^[1-9][0-9]{0,7}$/D', (string) $value);
    }

    private function name(mixed $value): ?string
    {
        return is_string($value) && mb_strlen($value) <= 128 && trim($value) !== '' && ! preg_match('/[\x00-\x1f\x7f<>]/', $value)
            ? trim($value) : null;
    }

    private function dimension(mixed $value, float $min, float $max): bool
    {
        return (is_int($value) || is_float($value)) && is_finite($value) && $value >= $min && $value <= $max;
    }
}
