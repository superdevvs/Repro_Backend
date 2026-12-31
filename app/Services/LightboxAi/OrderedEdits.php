<?php

namespace App\Services\LightboxAi;

use App\Models\{LightboxAiEdit, Shoot, ShootFile, ShootService, User};
use App\Services\MediaEnhance\EnhancementSource;
use App\Services\Shoots\{ShootAuthorizationSupport, ShootClientReleaseAccessService, ShootDownloadAssetClassifier, ShootEditingAssignmentService};

/** Fulfil an existing order without opening the client's Studio or spending their allowance. */
final class OrderedEdits
{
    public static function canEditPhoto(User $actor): bool
    {
        return in_array($actor->role, ['admin', 'superadmin', 'super_admin', 'editing_manager'], true);
    }

    public function __construct(
        private ShootAuthorizationSupport $access,
        private ShootDownloadAssetClassifier $types,
        private ShootClientReleaseAccessService $release,
    ) {}

    public function isReviewSource(Shoot $shoot, ShootFile $file): bool
    {
        if ($file->workflow_stage === ShootFile::STAGE_COMPLETED) return true;
        // Fotello verifies finished HDRs automatically. Check release of this photo,
        // since a different component on the same shoot may already be delivered.
        return $file->workflow_stage === ShootFile::STAGE_VERIFIED
            && (! $this->release->isApprovedFile($shoot, $file) || ! $this->access->isShootDeliveredForClientAccess($shoot));
    }

    public function orders(User $actor, Shoot $shoot, ShootFile $file, bool $lock = false): array
    {
        abort_unless(($actor->role === 'editor' || self::canEditPhoto($actor))
            && $actor->isAccountEligibleForAuthentication() && (int) $file->shoot_id === (int) $shoot->id
            && $this->isReviewSource($shoot, $file) && ! $file->is_hidden && ! $file->isClientHidden()
            && ! $file->isBlockedFromDelivery() && ! $file->isExtra() && ! $file->isIguideOfflinePackage()
            && ! in_array(strtolower((string) $file->media_type), ['raw', 'extra', 'additional', 'reference', 'iguide', 'floorplan'], true)
            && ! data_get($file->metadata, 'reference_only')
            && $this->types->isImage($file) && ! $this->types->isFloorplan($file) && ! $this->types->isVideo($file)
            && EnhancementSource::originalKeys($file) && $this->access->canInteractWithShootMediaFile($shoot, $file, $actor), 403);
        abort_if(array_intersect([$shoot->status, $shoot->workflow_status],
            ['on_hold', 'hold_on', 'cancelled', 'canceled', 'declined', 'requested', 'import_draft']), 403);

        $lines = $shoot->serviceItems()->with(['service', 'unit'])->whereNull('cancelled_at')
            ->where('is_deliverable', true)->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get();
        $source = $lines->firstWhere('id', $file->shoot_service_id);
        abort_if(($file->shoot_service_id && ! $source) || (! $source && $lines->contains('shoot_unit_id', '!=', null)), 403);
        $orders = [];
        foreach ($lines as $line) {
            if ((int) $line->shoot_unit_id !== (int) $source?->shoot_unit_id || ! $line->service
                || in_array($line->workflow_status, [ShootService::WORKFLOW_CANCELLED, ShootService::WORKFLOW_DELIVERED], true)
                || in_array($line->delivery_status, [ShootService::DELIVERY_CANCELLED, ShootService::DELIVERY_DELIVERED], true)) continue;
            if ($actor->role === 'editor') {
                // A one-off dispatch or an assignment on another service is insufficient.
                $target = new ShootFile(['shoot_id' => $shoot->id, 'shoot_service_id' => $line->id, 'media_type' => 'edited']);
                if (! app(ShootEditingAssignmentService::class)->canEditorAccessFile($shoot, $target, $actor)) continue;
            }
            $name = strtolower($line->service->name);
            $tool = match (true) {
                (bool) preg_match('/virtual\s+stag(ing|e)/', $name) => 'virtual-staging',
                (bool) preg_match('/(twilight|digital dusk)/', $name) => 'twilight',
                (bool) preg_match('/(green grass|grass enhancement|lawn)/', $name) => 'green-grass',
                (bool) preg_match('/(declutter|de-clutter|object removal|item removal)/', $name) => 'declutter',
                default => null,
            };
            if (! $tool || str_starts_with($name, 'historical package:')) continue;
            $qty = max(1, (int) $line->quantity);
            if (preg_match('/^(\d+)\s+twilight photos/i', $name, $match)) $qty *= max(1, (int) $match[1]);
            // The two products share a service line and a delivery destination. Capacity
            // and saved results are tracked independently by (quota_bucket, tool).
            $products = [$tool => $qty];
            if (preg_match('/^(\d+)\s+digital twilight\s+(\d+)\s+green grass bundle$/', trim($name), $bundle)) {
                $products = ['twilight' => (int) $bundle[1] * $qty, 'green-grass' => (int) $bundle[2] * $qty];
            }
            foreach ($products as $product => $limit) {
                $orders[] = ['id' => $line->id, 'tool' => $product, 'name' => $line->service->name,
                    'unit' => $line->unit?->label, 'limit' => $limit, 'bucket' => 'ordered-'.$line->id];
            }
        }
        return $orders;
    }

    /** Capacity is per source. A variation replaces a draft choice, never a second output. */
    public function available(array $order, ShootFile $file): int
    {
        $jobs = LightboxAiEdit::where('shoot_id', $file->shoot_id)->where('source_kind', 'ordered')
            ->where('quota_bucket', $order['bucket'])->where('tool', $order['tool'])
            ->where(fn ($q) => $q->whereIn('status', [...LightboxAiEdit::ACTIVE, 'publishing', 'published'])
                ->orWhere(fn ($q) => $q->where('status', 'ready')->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))))
            ->get(['shoot_file_id', 'status']);
        if ($jobs->where('shoot_file_id', $file->id)->contains(fn ($j) => in_array($j->status, ['published', 'publishing'], true))) return 0;
        return max(0, $order['limit'] - $jobs->where('shoot_file_id', '!=', $file->id)->unique('shoot_file_id')->count());
    }

    public function reserve(User $actor, Shoot $shoot, ShootFile $file, string $tool): string
    {
        $orders = $this->orders($actor, $shoot, $file, true);
        foreach ($orders as $order) {
            if ($order['tool'] === $tool && $this->available($order, $file)) return $order['bucket'];
        }
        abort(409, 'No remaining order for this edit on this unit. Refresh the photo and review its services.');
    }

    public function orderFor(LightboxAiEdit $edit, User $actor, Shoot $shoot, ShootFile $file): array
    {
        foreach ($this->orders($actor, $shoot, $file) as $order) {
            if ($order['bucket'] === $edit->quota_bucket && $order['tool'] === $edit->tool) return $order;
        }
        abort(403, 'The booked service or assignment has changed.');
    }
}
