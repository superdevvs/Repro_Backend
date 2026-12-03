<?php

namespace App\Services\Shoots;

use App\Models\{Shoot, ShootFile, ShootService, ShootUnit};
use Illuminate\Support\Collection;

class ShootMlsVideoSelection
{
    public function __construct(
        private readonly ShootUnitTourScope $scope,
        private readonly PublicTourVisibility $visibility,
    ) {}

    /** @return array{mode: string, file_id: ?int, content_version: ?int} */
    public function selection(Shoot|ShootUnit $target): array
    {
        $saved = $target->mls_video_selection ?? [];
        $mode = $saved['mode'] ?? 'automatic';

        return [
            'mode' => $mode,
            'file_id' => isset($saved['file_id']) ? (int) $saved['file_id'] : null,
            'content_version' => isset($saved['content_version']) ? (int) $saved['content_version'] : null,
        ];
    }

    public function fileVersion(ShootFile $file): int
    {
        return (int) ($file->content_version ?: 1);
    }

    public function isEligible(ShootFile $file): bool
    {
        $delivery = app(DeliveryPlanService::class);
        if (! in_array($file->workflow_stage, [ShootFile::STAGE_COMPLETED, ShootFile::STAGE_VERIFIED], true)
            || $delivery->contentKind($file) !== 'video' || ! $delivery->usableOutput($file) || $file->isClientHidden()) {
            return false;
        }

        if (! $file->shoot_service_id) {
            return true;
        }

        $item = $file->serviceItem;

        return $item && (int) $item->shoot_id === (int) $file->shoot_id
            && $item->is_deliverable && ! $item->cancelled_at
            && $item->workflow_status !== ShootService::WORKFLOW_CANCELLED
            && $item->delivery_status !== ShootService::DELIVERY_CANCELLED;
    }

    public function isScoped(Shoot $shoot, ?ShootUnit $unit, ShootFile $file): bool
    {
        return (int) $file->shoot_id === (int) $shoot->id
            && (! $unit || in_array((int) $file->shoot_service_id, $this->scope->fileLineIds($shoot, $unit), true));
    }

    /** @return Collection<int, ShootFile> */
    public function candidates(Shoot $shoot, ?ShootUnit $unit): Collection
    {
        return $shoot->files()->with('serviceItem')
            ->whereIn('workflow_stage', [ShootFile::STAGE_COMPLETED, ShootFile::STAGE_VERIFIED])
            ->when($unit, fn ($query) => $query->whereIn('shoot_service_id', $this->scope->fileLineIds($shoot, $unit)))
            ->latest('id')->get()->filter($this->isEligible(...))->values();
    }

    public function hasLegacyUnbrandedLabel(ShootFile $file): bool
    {
        return collect(data_get($file->metadata, 'labels', []))
            ->contains(fn ($label) => is_string($label) && preg_match('/\\bunbranded\\b/i', $label));
    }

    public function selectedFile(array $selection, Collection $files): ?ShootFile
    {
        if ($selection['mode'] !== 'file') {
            return null;
        }

        return $files->first(fn (ShootFile $file) => (int) $file->id === $selection['file_id']
            && $this->fileVersion($file) === $selection['content_version'] && $this->isEligible($file));
    }

    /** Reports the selection for the upcoming delivery, which can still be pending. */
    public function status(Shoot $shoot, ?ShootUnit $unit, Collection $files): array
    {
        $target = $unit ?? $shoot;
        $links = $target->tour_links ?? [];
        $selection = $this->selection($target);
        $shown = $this->visibility->isVisible($links, 'video', false);
        $manualUrl = $links['video_mls'] ?? null;
        $hasVideo = match ($selection['mode']) {
            'skip' => false,
            'file' => $this->selectedFile($selection, $files) !== null,
            default => (is_string($manualUrl) && preg_match('#^https?://#i', trim($manualUrl))
                    && filter_var(trim($manualUrl), FILTER_VALIDATE_URL) !== false)
                || (data_get($shoot->external_booking_payload, 'legacy_migration.released_to_history', false)
                    && $files->contains(fn (ShootFile $file) => $this->isEligible($file) && $this->hasLegacyUnbrandedLabel($file))),
        };

        return ['show_on_mls' => $shown, 'has_mls_video' => $shown && $hasVideo, 'mode' => $selection['mode']];
    }
}
