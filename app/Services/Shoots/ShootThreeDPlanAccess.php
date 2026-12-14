<?php

namespace App\Services\Shoots;

use App\Models\Shoot;
use App\Models\ShootFile;
use App\Models\ShootThreeDPlan;
use Illuminate\Support\Collection;

class ShootThreeDPlanAccess
{
    public function __construct(
        private GeneratedThreeDPlans $plans,
        private ReviewedThreeDPlan $reviewed,
        private PublicTourImage $publication,
        private PublicTourVisibility $visibility,
        private ShootClientReleaseAccessService $release,
        private DeliveryPlanService $delivery,
    ) {}

    public function guestPlan(Shoot $shoot, ?Collection $guestFiles = null): ?ShootThreeDPlan
    {
        if ((int) $shoot->id === ReviewedThreeDPlan::SHOOT_ID || $this->release->fullPaymentDownloadsLocked($shoot)) {
            return null;
        }
        $plan = $this->plans->current($shoot);

        return $plan && $this->releasedSources($shoot, $plan->source_file_ids, $guestFiles) ? $plan : null;
    }

    public function reviewedGuestHtml(Shoot $shoot, ?Collection $guestFiles = null): ?string
    {
        if ((int) $shoot->id !== ReviewedThreeDPlan::SHOOT_ID
            || $this->release->fullPaymentDownloadsLocked($shoot)
            || ! $this->reviewedSourceReleased($shoot, $guestFiles)) {
            return null;
        }

        return $this->reviewed->html();
    }

    /** @return array{revision: string, model: array}|null */
    public function reviewedModel(Shoot $shoot): ?array
    {
        if ((int) $shoot->id !== ReviewedThreeDPlan::SHOOT_ID || ! $this->reviewedSourceReleased($shoot)) {
            return null;
        }

        $html = $this->reviewed->html();
        $model = $html === null ? null : $this->reviewed->model($html);

        return $model === null ? null : ['revision' => hash('sha256', $html), 'model' => $model];
    }

    /** @return array{url: string, revision: string}|null */
    public function tourDescriptor(Shoot $shoot, string $audience): ?array
    {
        $candidate = $this->tourCandidate($shoot, $audience);
        if ($candidate === null) {
            return null;
        }
        $revision = $candidate['revision'];

        return [
            'url' => route('api.public.tour-3d-plan', [
                'shootId' => $shoot->id,
                'audience' => $audience,
                'revision' => $revision,
            ], false),
            'revision' => $revision,
        ];
    }

    public function tourModel(Shoot $shoot, string $audience, string $revision): ?array
    {
        $candidate = $this->tourCandidate($shoot, $audience);
        if ($candidate === null || ! hash_equals($candidate['revision'], $revision)) {
            return null;
        }

        return $candidate['model'] ?? $this->plans->read($candidate['plan']);
    }

    private function tourCandidate(Shoot $shoot, string $audience): ?array
    {
        if (! in_array($audience, ['branded', 'mls', 'g-mls'], true)
            || ! $this->visibility->isVisible((array) $shoot->tour_links, '3d_plan', $audience === 'branded')
            || ! $this->plans->enabledFor($shoot)
            || ! $this->publication->canPublish($shoot)
            || $shoot->units()->exists()) {
            return null;
        }

        if ((int) $shoot->id === ReviewedThreeDPlan::SHOOT_ID) {
            return $this->reviewedModel($shoot);
        }

        $plan = $this->plans->current($shoot);
        if (! $plan || $plan->status !== 'ready' || ! $this->releasedSources($shoot, $plan->source_file_ids)) {
            return null;
        }

        return ['revision' => $plan->fingerprint, 'plan' => $plan];
    }

    private function reviewedSourceReleased(Shoot $shoot, ?Collection $guestFiles = null): bool
    {
        $file = $guestFiles === null
            ? $shoot->files()->with('serviceItem')->find(ReviewedThreeDPlan::FLOORPLAN_ID)
            : $guestFiles->firstWhere('id', ReviewedThreeDPlan::FLOORPLAN_ID);

        return $file && (int) $file->content_version === ReviewedThreeDPlan::FLOORPLAN_VERSION
            && $this->releasedSources($shoot, [ReviewedThreeDPlan::FLOORPLAN_ID], collect([$file]));
    }

    private function releasedSources(Shoot $shoot, ?array $ids, ?Collection $guestFiles = null): bool
    {
        if (! $ids) {
            return false;
        }
        $files = $guestFiles === null
            ? $shoot->files()->with('serviceItem')->whereKey($ids)->get()
            : $guestFiles->whereIn('id', $ids);

        return $files->count() === count($ids) && $files->every(fn (ShootFile $file): bool =>
            (int) $file->shoot_id === (int) $shoot->id
            && $this->delivery->contentKind($file) === 'floorplan'
            && $this->release->isApprovedFile($shoot, $file)
            && $this->publication->canRetainPublishedFile($file, $shoot));
    }
}
