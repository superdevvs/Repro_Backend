<?php

namespace App\Services\LightboxAi;

use App\Models\{LightboxAiEdit, Shoot, ShootFile, ShootFileVersion, User};
use App\Services\Shoots\{MediaEnhancementAccess, MediaEnhancementStack, ShootAuthorizationSupport, ShootClientReleaseAccessService, ShootDownloadAssetClassifier};
use Illuminate\Support\Collection;

class EditAccess
{
    public function __construct(
        private MediaEnhancementAccess $access,
        private MediaEnhancementStack $stacks,
        private ShootClientReleaseAccessService $release,
        private ShootAuthorizationSupport $authorization,
        private ShootDownloadAssetClassifier $classifier,
    ) {}

    public function kind(ShootFile $file): string
    {
        if ($file->workflow_stage === ShootFile::STAGE_COMPLETED) return 'ordered';
        return $file->workflow_stage === ShootFile::STAGE_VERIFIED ? 'delivered' : 'raw';
    }

    public function members(User $actor, Shoot $shoot, ShootFile $file, array $hint = []): Collection
    {
        abort_unless((int) $file->shoot_id === (int) $shoot->id, 404);
        $file->setRelation('shoot', $shoot);
        if ($this->kind($file) === 'ordered') {
            abort_unless(app(OrderedEdits::class)->orders($actor, $shoot, $file), 403);
            abort_if(array_diff($hint, [$file->id]), 422);
            return collect([$file]);
        }
        abort_unless($this->access->canReadSource($actor, $shoot, $file), 403);

        if ($this->kind($file) === 'delivered') {
            abort_unless($this->classifier->isImage($file) && ! $this->classifier->isFloorplan($file)
                && ! $this->classifier->isVideo($file) && $this->release->isApprovedFile($shoot, $file)
                && $this->authorization->isShootDeliveredForClientAccess($shoot), 403);
            abort_if(array_diff($hint, [$file->id]), 422, 'The selected files do not belong to this photo.');
            return collect([$file]);
        }

        abort_unless(in_array($actor->role, ['admin', 'superadmin', 'editing_manager'], true)
            && $this->access->kind($file) === 'photo', 403);
        $members = $this->stacks->members($actor, $shoot, $file, $hint);
        abort_unless($members && $members->isNotEmpty(), 403, 'These exposures are no longer available together.');

        return $members;
    }

    public function snapshot(Collection $members): array
    {
        return $this->stacks->snapshot($members);
    }

    /** A changed bracket must never reveal a now-hidden exposure from an earlier preview. */
    public function authorizeJob(User $actor, Shoot $shoot, ShootFile $file, LightboxAiEdit $edit): Collection
    {
        abort_unless($edit->actor_id === (int) $actor->id && $edit->shoot_id === (int) $shoot->id
            && in_array((int) $file->id, $edit->source_ids, true), 404);
        $members = $this->members($actor, $shoot, $file);
        abort_unless($edit->source_ids === $members->pluck('id')->values()->all()
            && $edit->source_kind === $this->kind($members->first()), 409, 'The source exposures have changed.');

        if ($edit->source_kind === 'ordered') app(OrderedEdits::class)->orderFor($edit, $actor, $shoot, $file);
        return $members;
    }

    public function assertCurrent(LightboxAiEdit $edit): Collection
    {
        $actor = $edit->actor()->firstOrFail();
        abort_unless($actor->isAccountEligibleForAuthentication(), 403);
        $shoot = $edit->shoot()->firstOrFail();
        $file = $edit->file()->firstOrFail();
        $members = $this->authorizeJob($actor, $shoot, $file, $edit);
        if ($this->snapshot($members)['signature'] !== $edit->source_signature) {
            $ownPublication = $edit->status === 'published' && ! $edit->undone_at && $edit->source_kind === 'delivered'
                && $edit->version_id && ShootFileVersion::whereKey($edit->version_id)->where('status', 'published')
                    ->where('published_file_id', $file->id)->where('version', (int) ($file->content_version ?? 1))->exists();
            abort_unless($ownPublication, 409, 'The source photo has changed. Open its current version to make a new edit.');
        }

        return $members;
    }
}
