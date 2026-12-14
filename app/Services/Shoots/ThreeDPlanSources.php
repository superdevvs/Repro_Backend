<?php

namespace App\Services\Shoots;

use App\Models\Shoot;
use App\Models\ShootFile;
use App\Models\ShootService;
use App\Services\Media\MediaStorage;
use Illuminate\Support\Collection;

final class ThreeDPlanSources
{
    // Increment when a converter or source policy change requires new output.
    private const CONVERTER_VERSION = 1;

    public function __construct(private MediaStorage $media) {}

    public function enabledFor(int $shootId): bool
    {
        if (! config('shoot_3d_plans.enabled')) {
            return false;
        }

        $ids = config('shoot_3d_plans.shoot_ids', []);

        return $ids === [] || in_array((string) $shootId, array_map('strval', $ids), true);
    }

    /** @return array{files: list<ShootFile>, fingerprint: string, error: ?string, svg: ?array}|null */
    public function select(Shoot $shoot): ?array
    {
        if ((int) $shoot->id === ReviewedThreeDPlan::SHOOT_ID || ! $this->enabledFor((int) $shoot->id)
            || $shoot->isImportDraft() || $shoot->units()->exists()) {
            return null;
        }

        $files = $shoot->files()->where('media_type', 'floorplan')
            ->where('scan_status', ShootFile::SCAN_STATUS_CLEAN)->with('serviceItem')->orderBy('id')->get()
            ->filter(fn (ShootFile $file) => $this->eligible($file, $shoot));
        if ($files->isEmpty()) {
            return null;
        }

        $pdfs = $files->filter(fn (ShootFile $file) => $this->isPdf($file));
        $provider = $pdfs->filter(fn (ShootFile $file) => data_get($file->metadata, 'source') === 'iguide');
        if ($provider->isNotEmpty()) {
            return $this->selectIguide($provider, $shoot);
        }

        $manual = $this->distinct($pdfs->filter(fn (ShootFile $file) => blank(data_get($file->metadata, 'source'))));
        if ($manual->count() === 1) {
            return $this->result($shoot, [$manual->sole()]);
        }

        return $this->result($shoot, ($manual->isNotEmpty() ? $manual : $files)->values()->all(),
            $manual->isNotEmpty() ? 'ambiguous_source' : 'unsupported_source');
    }

    public function key(ShootFile $file): ?string
    {
        $key = $this->media->normalizeKey($file->path ?: $file->storage_path);

        return $key && str_starts_with($key, "shoots/{$file->shoot_id}/")
            && ! str_contains($key, '\\') && ! in_array('..', explode('/', $key), true)
            ? $key : null;
    }

    public function contentHash(ShootFile $file): ?string
    {
        $hash = data_get($file->metadata, 'provider_content_sha256') ?? data_get($file->metadata, 'floorplan_content_sha256');

        return is_string($hash) && preg_match('/^[a-f0-9]{64}$/D', $hash) ? $hash : null;
    }

    private function eligible(ShootFile $file, Shoot $shoot): bool
    {
        if (! in_array($file->workflow_stage, [ShootFile::STAGE_COMPLETED, ShootFile::STAGE_VERIFIED], true)
            || $file->is_hidden || $file->is_client_hidden || $file->is_extra || $file->isBlockedFromDelivery()
            || data_get($file->metadata, 'reference_only') || ! $this->key($file)) {
            return false;
        }

        $service = $file->serviceItem;
        if ($file->shoot_service_id && (! $service || (int) $service->shoot_id !== (int) $shoot->id || $service->shoot_unit_id
            || $service->cancelled_at || $service->workflow_status === ShootService::WORKFLOW_CANCELLED
            || $service->delivery_status === ShootService::DELIVERY_CANCELLED)) {
            return false;
        }

        if (data_get($file->metadata, 'source') !== 'iguide') {
            return true;
        }

        $identity = (string) data_get($file->metadata, 'provider_identity', '');

        return $identity !== '' && $identity === (string) $shoot->iguide_property_id;
    }

    /** @param Collection<int, ShootFile> $files */
    private function selectIguide(Collection $files, Shoot $shoot): array
    {
        if ($files->groupBy(fn (ShootFile $file) => (string) $file->shoot_service_id)->count() !== 1) {
            return $this->result($shoot, $files->values()->all(), 'ambiguous_source');
        }

        foreach (['pdf_imperial', 'pdf_metric'] as $key) {
            $preferred = $this->distinct($files->filter(fn (ShootFile $file) => data_get($file->metadata, 'iguide_asset_key') === $key));
            if ($preferred->count() === 1) {
                return $this->iguideResult($shoot, $preferred->sole());
            }
            if ($preferred->count() > 1) {
                return $this->result($shoot, $preferred->all(), 'ambiguous_source');
            }
        }

        $files = $this->distinct($files);

        return $files->count() === 1
            ? $this->iguideResult($shoot, $files->sole())
            : $this->result($shoot, $files->all(), 'ambiguous_source');
    }

    private function iguideResult(Shoot $shoot, ShootFile $pdf): array
    {
        $svg = $this->contentHash($pdf) !== null ? app(IguideThreeDArchive::class)->current($shoot, $pdf) : null;

        return $this->result($shoot, [$pdf], svg: $svg);
    }

    private function distinct(Collection $files): Collection
    {
        return $files->unique(fn (ShootFile $file) => $this->contentHash($file) ?? $this->key($file))->values();
    }

    private function isPdf(ShootFile $file): bool
    {
        return in_array('application/pdf', [$file->mime_type, $file->file_type], true);
    }

    /** @param list<ShootFile> $files */
    private function result(Shoot $shoot, array $files, ?string $error = null, ?array $svg = null): array
    {
        if ($error === null && (int) $files[0]->file_size > (int) config('shoot_3d_plans.max_source_bytes')) {
            $error = 'source_too_large';
        }

        $versions = array_map(fn (ShootFile $file) => [
            (int) $file->id, (int) $file->shoot_service_id, (int) $file->content_version,
            $this->key($file), (int) $file->file_size, $this->contentHash($file),
            data_get($file->metadata, 'provider_identity'), $this->isPdf($file),
        ], $files);

        $lineage = [self::CONVERTER_VERSION, (int) $shoot->id, $versions, $error];
        if ($svg !== null) {
            $lineage[] = $svg;
        }

        return [
            'files' => $files,
            'fingerprint' => hash('sha256', json_encode($lineage, JSON_THROW_ON_ERROR)),
            'error' => $error,
            'svg' => $svg,
        ];
    }
}
