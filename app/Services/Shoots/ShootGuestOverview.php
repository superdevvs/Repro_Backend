<?php

namespace App\Services\Shoots;

use App\Models\Shoot;
use App\Models\ShootFile;
use App\Models\ShootGuestShare;
use App\Support\ShootAddress;
use Illuminate\Support\Collection;

/** An explicit guest allowlist, never the authenticated shoot presenter. */
class ShootGuestOverview
{
    private const PLAN_3D_SHOOT_ID = 6044;

    private const PLAN_3D_FLOORPLAN_ID = 263086;

    private const PLAN_3D_PATH = 'app/private/shoots/6044/guest/3d-plan-floor-navigator-mobile.html';

    public function allowsFile(Shoot $shoot, ShootFile $file): bool
    {
        return (int) $file->shoot_id === (int) $shoot->id
            && app(ShootClientReleaseAccessService::class)->isApprovedFile($shoot, $file)
            && app(PublicTourImage::class)->canRetainPublishedFile($file, $shoot);
    }

    public function files(Shoot $shoot): Collection
    {
        $files = $shoot->files()->with('serviceItem')->get()->filter(fn (ShootFile $file) => $this->allowsFile($shoot, $file));
        return app(DeliveryMediaOrderService::class)->applyTo($shoot, $files)->values();
    }

    public function plan3dHtml(Shoot $shoot, ?Collection $guestFiles = null): ?string
    {
        if ((int) $shoot->id !== self::PLAN_3D_SHOOT_ID
            || app(ShootClientReleaseAccessService::class)->fullPaymentDownloadsLocked($shoot)) {
            return null;
        }

        $floorplan = $guestFiles === null
            ? $shoot->files()->with('serviceItem')->whereKey(self::PLAN_3D_FLOORPLAN_ID)->first()
            : $guestFiles->firstWhere('id', self::PLAN_3D_FLOORPLAN_ID);
        if (! $floorplan || app(DeliveryPlanService::class)->contentKind($floorplan) !== 'floorplan'
            || ! $this->allowsFile($shoot, $floorplan)) {
            return null;
        }

        $path = storage_path(self::PLAN_3D_PATH);
        $html = is_file($path) ? @file_get_contents($path) : false;

        // Verify the bytes served, including if the file changes between requests.
        return $html !== false && hash_equals(config('shoot_guest_3d_plan.sha256'), hash('sha256', $html))
            ? $html
            : null;
    }

    public function build(ShootGuestShare $share, string $token): array
    {
        $shoot = $share->shoot;
        $plan = app(DeliveryPlanService::class);
        $files = $this->files($shoot);
        $details = $shoot->property_details ?? [];
        $tours = app(ShootGuestTours::class)->build($shoot, $files, $token);
        $items = $shoot->serviceItems()->with('service')->get()->keyBy('id');
        $summaries = $plan->componentSummaries($shoot);
        $payload = [
            'property' => [
                'address' => ShootAddress::streetWithAptSuite($shoot->address, $details),
                'city' => $shoot->city, 'state' => $shoot->state, 'zip' => $shoot->zip,
                'beds' => $details['bedrooms'] ?? $details['beds'] ?? null,
                'baths' => $details['bathrooms'] ?? $details['baths'] ?? null,
                'sqft' => $details['sqft'] ?? $details['squareFeet'] ?? null,
            ],
            'services' => $items->filter(fn ($item) => $item->is_deliverable && ! $item->cancelled_at)
                ->map(fn ($item) => ['name' => $item->service?->name,
                    'components' => $summaries[$item->id] ?? [['label' => 'Delivery', 'status' => $item->delivery_status]]])->values()->all(),
            'files' => $files->map(fn ($file) => [
                'id' => $file->id, 'name' => $file->filename,
                'kind' => $plan->contentKind($file) ?? 'file',
                'gallery_edit_preset' => $file->galleryEditPreset(),
                'preview_url' => route('api.guest-shares.file', ['token' => $token, 'file' => $file->id]),
                'download_url' => route('api.guest-shares.file', ['token' => $token, 'file' => $file->id, 'download' => 1]),
                'mls_download_url' => app(ShootGuestArchiveFiles::class)->mlsPath($file)
                    ? route('api.guest-shares.file-mls', ['token' => $token, 'file' => $file->id]) : null,
                'mime_type' => $file->mime_type ?: $file->file_type,
                'size_bytes' => is_numeric($file->file_size) ? (int) $file->file_size : null,
                'width' => is_numeric(data_get($file->metadata, 'width')) ? (int) data_get($file->metadata, 'width') : null,
                'height' => is_numeric(data_get($file->metadata, 'height')) ? (int) data_get($file->metadata, 'height') : null,
            ])->all(),
            'tours' => collect($tours)->unique('url')->values()->all(),
            'expires_at' => $share->expires_at->toIso8601String(),
        ];

        if ($this->plan3dHtml($shoot, $files) !== null) {
            $payload['plan_3d'] = ['url' => route('api.guest-shares.3d-plan', ['token' => $token], false)];
        }

        return $payload;
    }
}
