<?php

namespace App\Observers;

use App\Models\ShootFile;
use App\Services\Shoots\GeneratedThreeDPlans;

/** Imports, clean scan releases and provider revisions all converge on ShootFile. */
class ThreeDPlanSourceObserver
{
    public function saved(ShootFile $file): void
    {
        $wasFloorplan = $file->getRawOriginal('media_type') === 'floorplan';
        if ((! $wasFloorplan && $file->media_type !== 'floorplan') || (! $file->wasRecentlyCreated && ! $file->wasChanged([
            'shoot_id', 'shoot_service_id', 'media_type', 'mime_type', 'file_type', 'file_size', 'path', 'storage_path',
            'content_version', 'metadata', 'scan_status', 'is_hidden', 'is_client_hidden', 'is_extra', 'workflow_stage',
        ]))) {
            return;
        }

        $plans = app(GeneratedThreeDPlans::class);
        $plans->refreshAfterCommit((int) $file->shoot_id);
        $originalShootId = (int) $file->getRawOriginal('shoot_id');
        if ($wasFloorplan && $originalShootId && $originalShootId !== (int) $file->shoot_id) {
            $plans->refreshAfterCommit($originalShootId);
        }
    }

    public function deleted(ShootFile $file): void
    {
        if ($file->media_type === 'floorplan') {
            app(GeneratedThreeDPlans::class)->refreshAfterCommit((int) $file->shoot_id);
        }
    }
}
