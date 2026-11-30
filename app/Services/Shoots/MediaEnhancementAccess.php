<?php

namespace App\Services\Shoots;

use App\Models\ListingStudioSubscription;
use App\Models\Shoot;
use App\Models\ShootFile;
use App\Models\User;
use App\Services\MediaEnhance\EnhancementSource;

class MediaEnhancementAccess
{
    private const STAFF = ['admin', 'superadmin', 'editing_manager'];

    public function __construct(
        private ShootAuthorizationSupport $authorization,
        private ShootDownloadAssetClassifier $classifier,
        private ShootClientReleaseAccessService $release,
    ) {}

    public function kind(ShootFile $file): ?string
    {
        if ($this->classifier->isVideo($file)) return 'video';
        if (! in_array($file->workflow_stage, [null, ShootFile::STAGE_TODO], true)
            || $file->isExtra() || $file->is_ai_edited || $file->source_file_id
            || data_get($file->metadata, 'reference_only') || $this->classifier->isFloorplan($file)
            || in_array(strtolower((string) $file->media_type), ['edited', 'extra', 'reference', 'additional', 'floorplan', 'iguide'], true)) return null;
        return ($this->authorization->isRawCameraFile($file) || $this->classifier->isImage($file)) ? 'photo' : null;
    }

    public function canUse(User $user, Shoot $shoot, ShootFile $file): bool
    {
        return $this->kind($file) !== null && $this->canReadSource($user, $shoot, $file);
    }

    /** Also protects retrieval of private copies purchased before the raw-only workflow. */
    public function canReadSource(User $user, Shoot $shoot, ShootFile $file): bool
    {
        if ((int) $file->shoot_id !== (int) $shoot->id || $file->is_hidden || $file->isClientHidden()
            || $file->isBlockedFromDelivery() || $file->isIguideOfflinePackage()
            || ! EnhancementSource::originalKeys($file)) {
            return false;
        }
        if (in_array($user->role, self::STAFF, true)) {
            return $this->authorization->canInteractWithShootMediaFile($shoot, $file, $user);
        }

        return $user->role === 'client'
            && (int) $shoot->client_id === (int) $user->id
            && $this->authorization->isShootDeliveredForClientAccess($shoot)
            && $this->authorization->canDownloadShootMediaFile($shoot, $file, $user)
            && $this->release->isApprovedFile($shoot, $file)
            && ! $this->release->isFileReleaseLocked($shoot, $file, $user);
    }

    public function canApply(User $user, Shoot $shoot, ShootFile $file): bool
    {
        return $this->canUse($user, $shoot, $file);
    }

    public function canPublish(User $user, Shoot $shoot, ShootFile $file): bool
    {
        return in_array($user->role, self::STAFF, true) && $this->canUse($user, $shoot, $file);
    }

    public function hasPro(User $user): bool
    {
        return ListingStudioSubscription::where('client_id', $user->id)->where('livemode', true)
            ->whereIn('plan_code', ['pro', 'studio'])->where('status', 'active')
            ->where('sync_status', 'synced')->where('latest_invoice_status', 'paid')
            ->whereNotNull('last_paid_at')->where('current_period_start', '<=', now())
            ->where('current_period_end', '>', now())->exists();
    }
}
