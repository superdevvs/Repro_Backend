<?php

namespace App\Services\StudioVideo;

use App\Models\StudioWorkspace;
use App\Services\ListingStudio\ListingStudioCatalogService;
use Illuminate\Support\Facades\Storage;

/**
 * The price of one Create video, from the saved timeline: a base price for the first version,
 * a smaller price for each extra version (Video 2, Video 3) and a price for each AI clip that still
 * has to be generated. Photos a full-width reel still has to extend are counted and, when a price is set,
 * charged too. Branded and unbranded copies of a version are one version. Clips already
 * generated for this project are reused, so a re-render after a text or music edit costs only the base.
 */
class VideoPricing
{
    public function __construct(private ClipPlanner $planner) {}

    /** @return array{currency: string, versions: int, aiClips: int, reusedClips: int, extendedPhotos: int, lines: list<array{label: string, quantity: int, unitCents: int, cents: int}>, basePriceCents: int, discountPercent: int, discountCents: int, totalPriceCents: int, creditCostCents: int, planCode: ?string, catalogVersion: string} */
    public function quote(StudioWorkspace $workspace, ?string $planCode = null): array
    {
        $config = config('listing-studio.video_pricing', []);
        $versions = collect($workspace->config['timeline']['variants'] ?? [])->filter(fn ($variant) => ! empty($variant['clips']))->count();
        $continuous = isset($workspace->config['timeline']['continuousReel']);
        $new = $reused = 0;
        foreach (array_keys($this->planner->plan($workspace)) as $fingerprint) {
            ClipPlanner::hasClip($workspace, $fingerprint) ? $reused++ : $new++;
        }
        $extended = $continuous ? 0 : count(array_filter($this->planner->fitKeys($workspace),
            fn (string $key) => ! Storage::disk(config('studio_videos.disk', 'studio_videos'))->exists(ClipPlanner::framePath($workspace, $key))));
        $lines = [];
        $line = function (string $label, int $quantity, int $unit) use (&$lines): void {
            if ($quantity > 0) {
                $lines[] = ['label' => $label, 'quantity' => $quantity, 'unitCents' => $unit, 'cents' => $quantity * $unit];
            }
        };
        $line((string) ($config['name'] ?? 'Listing video'), min(1, $versions), (int) ($config['base_cents'] ?? 0));
        $line('Extra version', max(0, $versions - 1), (int) ($config['extra_version_cents'] ?? 0));
        $reelLabel = ! empty($workspace->config['timeline']['continuousReel']['loop'])
            ? '30-second Reel (25-second tour + 5-second return)' : 'Continuous Reel (30 seconds)';
        $line($continuous ? $reelLabel : 'AI clip', $new, (int) ($config['ai_clip_cents'] ?? 0));
        if (($extendedCents = (int) ($config['extended_photo_cents'] ?? 0)) > 0) {
            $line('Extended photo', $extended, $extendedCents);
        }
        $total = array_sum(array_column($lines, 'cents'));

        return ['currency' => 'usd', 'versions' => $versions, 'aiClips' => $new, 'reusedClips' => $reused, 'extendedPhotos' => $extended, 'lines' => $lines,
            'basePriceCents' => $total, 'discountPercent' => 0, 'discountCents' => 0, 'totalPriceCents' => $total,
            'creditCostCents' => $total, 'planCode' => $planCode, 'catalogVersion' => app(ListingStudioCatalogService::class)->version()];
    }
}
