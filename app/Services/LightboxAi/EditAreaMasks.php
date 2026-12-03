<?php

namespace App\Services\LightboxAi;

use App\Jobs\DetectLightboxArea;
use App\Models\{LightboxAiEdit, Shoot, ShootFile, User};
use App\Exceptions\EnhancementInputException;
use App\Exceptions\LawnSelectionRequired;
use App\Services\IguideLab\LabMachineSegmentationTransport;
use App\Support\LockedWrite;
use Illuminate\Support\Facades\DB;

class EditAreaMasks
{
    public const TOOLS = ['green-grass', 'sky-replacement'];
    public const SELECTION_TOOLS = [...self::TOOLS, 'declutter'];

    /** The first key receives new reservations. Older keys only resolve an explicitly retained token. */
    public static function sourceKeys(int $actor, int $shoot, int $file, string $signature, ?int $parent, string $tool): array
    {
        $versions = match ($tool) {
            'declutter' => ['declutter-items-v1'],
            'sky-replacement' => ['sky-u2net-matte-v1', 'sam-3.1-v1'],
            default => ['sam-3.1-v1'],
        };
        return array_map(fn ($version) => hash('sha256', json_encode([$version, $actor, $shoot, $file, $signature, $parent, $tool], JSON_THROW_ON_ERROR)), $versions);
    }

    public static function path(string $token): string
    {
        return 'lightbox-area-'.$token.'.png';
    }

    public static function ready(array $sourceKeys, string $token): bool
    {
        return DB::table('lightbox_area_selections')->whereIn('source_key', $sourceKeys)->where('token', $token)->where('state', 'ready')->exists()
            && EditFiles::disk()->exists(self::path($token));
    }

    public static function forEdit(LightboxAiEdit $edit): ?string
    {
        $token = $edit->options['auto_mask'] ?? null;
        if (! $token) return null;
        $sourceKeys = self::sourceKeys($edit->actor_id, $edit->shoot_id, $edit->shoot_file_id, $edit->source_signature, $edit->parent_id, $edit->tool);
        $disk = EditFiles::disk();
        $snapshot = EditFiles::path($edit->id, 'area.png');
        if (! $disk->exists($snapshot)) {
            if (! self::ready($sourceKeys, $token)) throw new EnhancementInputException('The automatic selection has expired. Select an area again.');
            EditFiles::put($snapshot, $disk->get(self::path($token)));
        }
        return $disk->get($snapshot);
    }

    /** A default lawn edit and the interactive selector share the same SAM submission. */
    public function automaticLawn(LightboxAiEdit $edit): ?string
    {
        try {
            $token = $this->reserve($edit->actor()->firstOrFail(), $edit->shoot()->firstOrFail(), $edit->file()->firstOrFail(),
                $edit->source_signature, $edit->parent_id, $edit->tool, true);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            if (in_array($e->getStatusCode(), [429, 503], true)) throw new LawnSelectionRequired;
            throw $e;
        }
        $state = DB::table('lightbox_area_selections')->where('token', $token)->value('state');
        if (in_array($state, ['queued', 'submitting', 'polling'], true)) return null;
        if ($state !== 'ready' || ! EditFiles::disk()->exists(self::path($token))) throw new LawnSelectionRequired;
        return EditFiles::disk()->get(self::path($token));
    }

    public function reserve(User $actor, Shoot $shoot, ShootFile $file, string $signature, ?int $parent, string $tool, bool $previewReserved = false): string
    {
        [$sourceKey] = self::sourceKeys($actor->id, $shoot->id, $file->id, $signature, $parent, $tool);
        $rows = DB::table('lightbox_area_selections')->where('source_key', $sourceKey);
        $row = (clone $rows)->first();
        if ($this->reusable($row)) return $row->token;
        return LockedWrite::run(fn () => DB::transaction(function () use ($rows, $sourceKey, $actor, $shoot, $file, $signature, $parent, $tool, $previewReserved) {
            $actor = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $row = (clone $rows)->lockForUpdate()->first();
            if ($this->reusable($row)) return $row->token;
            $available = match ($tool) {
                'declutter' => DeclutterItems::configured(),
                'sky-replacement' => app(SkyMask::class)->ready(),
                default => app(LabMachineSegmentationTransport::class)->ready(),
            };
            abort_unless($available, 503, 'Automatic selection is unavailable. You can mark the area manually.');
            $allowance = app(EditAllowance::class);
            $period = $allowance->period($actor);
            $balance = $allowance->balances($actor, $period)[$tool];
            abort_unless($previewReserved || $balance['unlimited'] || $balance['remaining'] > 0, 429, 'No previews remaining for this edit.');
            // An existing, recent completed response can be downloaded again without a paid submission.
            if ($row && $row->state === 'ready' && $row->receipt && $row->created_at > now()->subMinutes(5)->toDateTimeString()) {
                $token = $row->token;
                $rows->update(['state' => 'polling', 'updated_at' => now()]);
            } else {
                // Separate generation tokens keep a previously approved edit and a late worker tied to the exact mask they used.
                $token = bin2hex(random_bytes(32));
                DB::table('lightbox_area_selections')->updateOrInsert(['source_key' => $sourceKey], ['token' => $token,
                    'actor_id' => $actor->id, 'tool' => $tool, 'state' => 'queued', 'account' => null, 'receipt' => null,
                    'width' => null, 'height' => null, 'items' => null, 'created_at' => now(), 'updated_at' => now()]);
            }
            DetectLightboxArea::dispatch($actor->id, $shoot->id, $file->id, $signature, $parent, $tool, $token)->beforeCommit();
            return $token;
        }), 'lightbox-area.reserve');
    }

    private function reusable(?object $row): bool
    {
        if (! $row || $row->state === 'expired') return false;
        if ($row->tool === 'declutter') {
            if (in_array($row->state, ['failed','unconfirmed'], true)) return $row->updated_at > now()->subMinutes(2)->toDateTimeString();
            return $row->state !== 'ready' || $row->items !== null;
        }
        if ($row->tool === 'sky-replacement' && $row->state === 'failed') return false;
        return $row->state !== 'ready' || EditFiles::disk()->exists(self::path($row->token));
    }
}
