<?php

namespace App\Services\SocialStudio;

use App\Exceptions\PublicApiException;
use App\Exceptions\Scanning\ClamAvUnavailable;
use App\Models\Shoot;
use App\Models\ShootFile;
use App\Models\User;
use App\Services\MarketingStudio\MarketingStudioAccess;
use App\Services\RolePermissionService;
use App\Services\Scanning\ClamAvClient;
use App\Services\Shoots\ShootAuthorizationSupport;
use App\Services\Shoots\ShootClientReleaseAccessService;
use App\Services\Shoots\ShootFileAccessService;
use App\Services\Users\ImpersonationAccess;
use App\Support\LockedWrite;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class SocialMedia
{
    private const TYPES = ['image/jpeg', 'image/png', 'image/webp', 'video/mp4', 'video/webm', 'video/quicktime'];

    public function __construct(
        private readonly ShootAuthorizationSupport $access,
        private readonly ShootClientReleaseAccessService $release,
        private readonly ShootFileAccessService $files,
    ) {}

    public function listings(User $user, string $search, int $page): array
    {
        $query = $this->eligible($user)->when($search !== '', fn ($q) => $q->where(fn ($s) => $s->where('address', 'like', '%'.$search.'%')->orWhere('city', 'like', '%'.$search.'%')
            ->orWhere('zip', 'like', '%'.$search.'%')));
        $page = $query->orderByRaw('coalesce(admin_verified_at,completed_at) desc')->orderByDesc('id')->simplePaginate(10, ['*'], 'page', $page);

        return ['listings' => $page->getCollection()->map(fn ($shoot) => $this->listing($user, $shoot))->filter()->values()->all(),
            'hasMore' => $page->hasMorePages()];
    }

    public function eligible(User $user): Builder
    {
        $query = Shoot::query();
        if (MarketingStudioAccess::staff($user)) {
            $permissions = app(RolePermissionService::class)->effectivePayloadForUser($user)['permissionIds'];
            if (array_diff(['media-view', 'media-download', 'edited-media-view'], $permissions)) {
                return $query->whereRaw('1 = 0');
            }
            $this->access->scopeAccessibleShootMedia($query, $user);
        } elseif (MarketingStudioAccess::rep($user)) {
            $query->whereIntegerInRaw('client_id', MarketingStudioAccess::repClientIds($user))
                ->with('client:id,role,secondary_roles,metadata,created_by_id,account_status,locked_at,deleted_at');
        } else {
            $query->where('client_id', $user->id);
        }

        return $query
            ->whereIn('workflow_status', ['delivered', 'completed', 'active'])
            ->whereNotIn('status', ['cancelled', 'canceled', 'declined', 'on_hold', 'hold_on', 'import_draft'])
            ->whereNotNull('total_quote')
            ->where(fn ($q) => $q->where('payment_status', 'paid')->orWhere('total_quote', '<=', 0))
            ->whereHas('files', fn ($q) => $q->where('workflow_stage', ShootFile::STAGE_VERIFIED))
            ->with(['payments', 'files' => fn ($q) => $q->where('workflow_stage', ShootFile::STAGE_VERIFIED)
                ->with('serviceItem')->orderBy('sort_order')->orderBy('id')]);
    }

    private function payableAndReleased(Shoot $shoot): bool
    {
        if (! $this->access->isShootDeliveredForClientAccess($shoot) || $this->release->isPublicReleaseLocked($shoot)) {
            return false;
        }

        // A payment reversal supersedes a stale stored "paid" status. Legacy paid shoots can predate the ledger.
        return ! $shoot->payments->count() || round((float) $shoot->total_quote - $shoot->calculateCanonicalTotalPaid(), 2) <= 0;
    }

    /**
     * Layout guidance only. Keep floorplans out of the editable-photo and rep hero pools.
     * As for photos, ownership or current assignment, payment and file release are all required.
     *
     * @return array<int, array{fileId: int, name: string}>
     */
    public function reelFloorplans(User $user, int $shootId): array
    {
        $shoot = $this->eligible($user)->with(['files' => fn ($q) => $q->where('media_type', 'floorplan')
            ->where('workflow_stage', ShootFile::STAGE_VERIFIED)->with('serviceItem')->orderBy('sort_order')->orderBy('id')])
            ->find($shootId);
        if (! $shoot || ! $this->payableAndReleased($shoot)) {
            return [];
        }
        $rep = MarketingStudioAccess::rep($user);
        $plans = [];
        foreach ($shoot->files as $file) {
            $file->setRelation('shoot', $shoot);
            $raster = ['image/jpeg', 'image/png', 'image/webp'];
            if ($file->isClientHidden() || $file->is_hidden || ! $file->isClearedForProcessing() || $file->isExtra()
                || ($file->mime_type && ! in_array(strtolower($file->mime_type), $raster, true))
                || ! in_array($this->mediaType($file), $raster, true)
                || ! $this->access->isImageMediaFile($file) || ! $this->release->isApprovedFile($shoot, $file)
                || $this->release->isFileReleaseLocked($shoot, $file, $user)
                || (! $rep && ! $this->access->canDownloadShootMediaFile($shoot, $file, $user))) {
                continue;
            }
            $plans[$file->id] = ['fileId' => $file->id, 'name' => (string) $file->filename];
        }

        return $plans;
    }

    private function mediaType(ShootFile $file): ?string
    {
        $mime = strtolower((string) ($file->mime_type ?: $file->file_type));
        if (in_array($mime, self::TYPES, true)) {
            return $mime;
        }

        return match (strtolower(pathinfo((string) $file->filename, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp',
            'mp4' => 'video/mp4', 'mov' => 'video/quicktime', 'webm' => 'video/webm',
            default => null,
        };
    }

    private function allowed(User $user, Shoot $shoot, ShootFile $file): bool
    {
        $file->setRelation('shoot', $shoot);

        return ! $file->isClientHidden() && $this->mediaType($file)
            && $this->release->isApprovedFile($shoot, $file)
            && ! $this->release->isFileReleaseLocked($shoot, $file, $user)
            && (MarketingStudioAccess::rep($user)
                ? $this->access->isClientManageableEditedFile($file) && $file->isClearedForProcessing()
                    && ! $file->isExtra() && ! in_array(strtolower((string) $file->media_type), ['floorplan', 'iguide'], true)
                : $this->access->canDownloadShootMediaFile($shoot, $file, $user));
    }

    /** Recheck current assignments and payment/release for every saved source and worker.
     * @return array<int, array<int, true>> keyed by shoot id, then verified photo id
     */
    public function repPhotos(User $user, array $shootIds, ?array $fileIds = null): array
    {
        if (! $shootIds || ! MarketingStudioAccess::rep($user)) {
            return [];
        }
        $allowed = [];
        $query = $this->eligible($user)->without('client')->whereKey(array_unique($shootIds));
        // Preview and worker checks need just their requested frames, even on large shoots.
        if ($fileIds !== null) {
            $query->with(['files' => fn ($q) => $q->whereKey($fileIds)
                ->where('workflow_stage', ShootFile::STAGE_VERIFIED)->with('serviceItem')]);
        }
        foreach ($query->get() as $shoot) {
            if (! $this->payableAndReleased($shoot)) {
                continue;
            }
            foreach ($shoot->files as $file) {
                if ($this->access->isClientHeroEligibleFile($file) && $this->allowed($user, $shoot, $file)) {
                    $allowed[$shoot->id][$file->id] = true;
                }
            }
        }

        return $allowed;
    }

    // Stable authenticated references scoped to account and source version. Authorization is always checked again.
    private function ref(User $user, Shoot $shoot, ?ShootFile $file = null): string
    {
        $data = pack('JJ', $shoot->id, $file?->id ?? 0);
        $kind = $file ? 'f' : 'l';
        $binding = implode('|', [$kind, $user->id, $file?->content_version, $file?->path, $file?->storage_path]);
        $mac = substr(hash_hmac('sha256', $data.$binding, app('encrypter')->getKey(), true), 0, 16);

        return $kind.rtrim(strtr(base64_encode($data.$mac), '+/', '-_'), '=');
    }

    private function decode(string $id, string $kind): array
    {
        $bytes = base64_decode(strtr(substr($id, 1), '-_', '+/'), true);
        abort_unless(str_starts_with($id, $kind) && strlen((string) $bytes) === 32, 404);

        return unpack('Jshoot/Jfile', $bytes);
    }

    public function listing(User $user, Shoot $shoot): ?array
    {
        if (! MarketingStudioAccess::staff($user) && (int) $shoot->client_id !== (int) $user->id
            && (! MarketingStudioAccess::rep($user) || ! $shoot->client?->isAccountEligibleForAuthentication()
                || ! app(ImpersonationAccess::class)->assignedClient($user, $shoot->client))) {
            return null;
        }
        if (! $this->payableAndReleased($shoot)) {
            return null;
        }
        $assets = [];
        foreach ($shoot->files as $file) {
            if ($this->allowed($user, $shoot, $file)) {
                $assets[] = ['id' => $this->ref($user, $shoot, $file), 'fileId' => (int) $file->id, 'name' => basename($file->filename),
                    'mime' => $this->mediaType($file), 'size' => (int) $file->file_size];
            }
        }
        if (! $assets) {
            return null;
        }
        $cover = collect($assets)->first(fn ($a) => str_starts_with($a['mime'], 'image/')) ?? $assets[0];

        return ['id' => $this->ref($user, $shoot), 'shootId' => (int) $shoot->id, 'address' => (string) $shoot->address,
            'city' => (string) $shoot->city, 'state' => (string) $shoot->state, 'zip' => (string) $shoot->zip,
            'deliveredAt' => ($shoot->admin_verified_at ?? $shoot->completed_at)?->toIso8601String(),
            'assetCount' => count($assets), 'assets' => $assets, 'coverId' => $cover['id']];
    }

    /** Printed pieces and reel cuts may mix owner uploads with released files from several listings. */
    public function designSources(User $user, array $ids): void
    {
        $uploads = array_filter($ids, fn ($id) => Str::isUuid($id));
        $this->sources($user, null, $uploads);
        $files = array_diff($ids, $uploads);
        if (! $files) {
            return;
        }
        abort_if(array_diff($files, array_keys($this->releasedFiles($user, $files))), 404);
    }

    /** Batch the current release checks for a page of designs. An expired source just loses its thumbnail. */
    public function previewTypes(User $user, array $ids): array
    {
        $uploads = array_filter($ids, fn ($id) => Str::isUuid($id));
        $files = array_diff($ids, $uploads);
        $types = $files ? $this->releasedFiles($user, $files) : [];
        if ($uploads) {
            $owned = DB::table('social_assets')->where('client_id', $user->id)
                ->whereIn('id', $uploads)->whereIn('mime', self::TYPES)->pluck('mime', 'id')->all();
            if ($owned) {
                try {
                    $this->checkDerivatives($user, array_keys($owned));
                } catch (ModelNotFoundException|NotFoundHttpException) {
                    // Isolate any withdrawn derivative without hiding the other designs.
                    foreach (array_keys($owned) as $id) {
                        try {
                            $this->checkDerivatives($user, [$id]);
                        } catch (ModelNotFoundException|NotFoundHttpException) {
                            unset($owned[$id]);
                        }
                    }
                }
            }
            $types += $owned;
        }

        return $types;
    }

    private function releasedFiles(User $user, array $ids): array
    {
        $requested = [];
        foreach ($ids as $id) {
            $ref = $this->decode($id, 'f');
            $requested[$ref['shoot']][$ref['file']] = $id;
        }
        $types = [];
        foreach ($this->eligible($user)->whereKey(array_keys($requested))->get() as $shoot) {
            if (! $this->payableAndReleased($shoot)) {
                continue;
            }
            foreach ($shoot->files as $file) {
                $id = $requested[$shoot->id][$file->id] ?? null;
                if ($id && hash_equals($this->ref($user, $shoot, $file), $id) && $this->allowed($user, $shoot, $file)) {
                    $types[$id] = $this->mediaType($file);
                }
            }
        }

        return $types;
    }

    public function sources(User $user, ?string $listing, array $ids, bool $verifyUploads = false): void
    {
        $uploads = array_filter($ids, fn ($id) => Str::isUuid($id));
        $references = array_diff($ids, $uploads);
        if ($uploads && DB::table('social_assets')->where('client_id', $user->id)->whereIn('id', $uploads)->count() !== count(array_unique($uploads))) {
            abort(404);
        }
        if ($uploads && $verifyUploads) {
            $this->rendered($user, array_unique($uploads));
        } elseif ($uploads) {
            $this->checkDerivatives($user, $uploads);
        }
        if (! $listing) {
            abort_if((bool) $references, 404);

            return;
        }
        $result = $this->findListing($user, $listing);
        abort_if((bool) array_diff($references, array_column($result['assets'], 'id')), 404);
    }

    public function findListing(User $user, string $listing): array
    {
        $shoot = $this->eligible($user)->findOrFail($this->decode($listing, 'l')['shoot']);
        $result = $this->listing($user, $shoot);
        abort_unless($result && hash_equals($result['id'], $listing), 404);

        return $result;
    }

    /** Social cards include the complete design, so recheck the page before returning it. */
    public function availableDesigns(User $user, array $designs): array
    {
        $listingIds = array_unique(array_filter(array_column($designs, 'listingId')));
        $shootIds = array_map(fn ($id) => $this->decode($id, 'l')['shoot'], $listingIds);
        $listings = [];
        if ($shootIds) {
            foreach ($this->eligible($user)->whereKey($shootIds)->get() as $shoot) {
                if ($listing = $this->listing($user, $shoot)) {
                    $listings[$listing['id']] = array_column($listing['assets'], 'id');
                }
            }
        }
        $uploads = array_filter(array_merge(...array_column($designs, 'assetIds')), fn ($id) => Str::isUuid($id));
        $owned = array_keys($this->previewTypes($user, array_unique($uploads)));

        return array_values(array_filter($designs, function ($design) use ($listings, $owned) {
            $id = $design['listingId'];

            return (! $id || isset($listings[$id])) && ! array_diff($design['assetIds'], $owned, $listings[$id] ?? []);
        }));
    }

    public function upload(User $user, UploadedFile $file): array
    {
        $path = $file->getRealPath();
        $mime = mime_content_type($path);
        $size = filesize($path);
        if (! $size || $size > 150 * 1024 * 1024 || ! in_array($mime, self::TYPES, true)) {
            throw new PublicApiException('Choose a supported image or video up to 150 MB.', 'unsupported_media');
        }
        $checksum = hash_file('sha256', $path);
        $key = ['client_id' => $user->id, 'checksum' => $checksum];
        if ($existing = DB::table('social_assets')->where($key)->first()) {
            return $this->metadata($existing);
        }
        if (config('clamav.scan_on_upload', true)) {
            try {
                if (! app(ClamAvClient::class)->scan($path)->isClean()) {
                    throw new PublicApiException('The file did not pass the upload scan.', 'media_rejected');
                }
            } catch (ClamAvUnavailable) {
                throw new PublicApiException('The upload scan is unavailable. Please try again.', 'scan_unavailable', 503);
            }
        }
        if (str_starts_with($mime, 'image/')) {
            $image = @getimagesize($path);
            if (! $image || $image['mime'] !== $mime || $image[0] * $image[1] > 60000000) {
                throw new PublicApiException('Choose an image with up to 60 megapixels.', 'invalid_image');
            }
        }

        $id = (string) Str::uuid();
        $disk = Storage::disk('social_studio');
        $filename = (string) Str::limit(basename(str_replace('\\', '/', $file->getClientOriginalName())), 190, '');
        $target = $user->id.'/'.$id;
        $written = false;
        try {
            if (! $disk->putFileAs((string) $user->id, $file, $id, ['visibility' => 'private'])) {
                throw new PublicApiException('Upload storage is temporarily unavailable.', 'storage_unavailable', 503);
            }
            $row = LockedWrite::run(fn () => DB::transaction(function () use ($id, $key, $filename, $size, $mime) {
                DB::table('users')->where('id', $key['client_id'])->lockForUpdate()->first(['id']);
                if ($other = DB::table('social_assets')->where($key)->first()) {
                    return $other;
                }
                $used = DB::table('social_assets')->where('client_id', $key['client_id'])->sum('size');
                if ($used + $size > config('social_studio.client_storage_bytes')) {
                    throw new PublicApiException('Your Social Studio storage is full.', 'storage_limit', 409);
                }
                $row = $key + compact('id', 'mime', 'size') + ['name' => $filename, 'created_at' => now()];
                DB::table('social_assets')->insert($row);

                return (object) $row;
            }), 'social.upload');
            $written = $row->id === $id;

            return $this->metadata($row);
        } finally {
            if (! $written) {
                $disk->delete($target);
            }
        }
    }

    private function metadata(object $row): array
    {
        return ['id' => $row->id, 'name' => $row->name, 'mime' => $row->mime, 'size' => $row->size];
    }

    public function rendered(User $user, array $ids): array
    {
        $this->checkDerivatives($user, $ids);
        $assets = DB::table('social_assets')->where('client_id', $user->id)->whereIn('id', $ids)->get()->keyBy('id');

        return array_map(function ($id) use ($user, $assets) {
            $asset = $assets->get($id);
            abort_unless($asset, 404);
            $path = Storage::disk('social_studio')->path($user->id.'/'.$asset->id);
            abort_unless(is_readable($path) && hash_equals($asset->checksum, hash_file('sha256', $path)), 404);

            return $this->metadata($asset) + ['path' => $path];
        }, $ids);
    }

    /** An approved export inherits its immutable source version's listing release on every subsequent use. */
    private function checkDerivatives(User $user, array $ids): void
    {
        $versions = DB::table('social_posts as p')
            ->join('social_design_versions as v', fn ($join) => $join
                ->on('p.design_id', '=', 'v.design_id')->on('p.version', '=', 'v.version'))
            ->where('p.client_id', $user->id)->whereNotNull('v.payload->listingId')
            ->where(function ($q) use ($ids) {
                foreach (array_unique($ids) as $id) {
                    $q->orWhereJsonContains('p.payload->assetIds', $id);
                }
            })->select(['p.design_id', 'p.version', 'v.payload'])->distinct()->cursor();
        $listings = [];
        foreach ($versions as $row) {
            $data = json_decode($row->payload, true, 512, JSON_THROW_ON_ERROR);
            $listing = $data['listingId'];
            if (! isset($listings[$listing])) {
                $listings[$listing] = array_column($this->findListing($user, $listing)['assets'], 'id');
            }
            foreach ($data['assetIds'] as $asset) {
                abort_if(! Str::isUuid($asset) && ! in_array($asset, $listings[$listing], true), 404);
            }
        }
    }

    public function download(User $user, string $id): BinaryFileResponse
    {
        $temp = null;
        if (Str::isUuid($id)) {
            $asset = $this->rendered($user, [$id])[0];
            $path = $asset['path'];
            $mime = $asset['mime'];
        } else {
            $ref = $this->decode($id, 'f');
            $shoot = $this->eligible($user)->findOrFail($ref['shoot']);
            $file = $shoot->files->firstWhere('id', $ref['file']);
            abort_unless($file && hash_equals($this->ref($user, $shoot, $file), $id)
                && $this->payableAndReleased($shoot) && $this->allowed($user, $shoot, $file), 404);
            $path = $this->files->findLocalFilePath($file) ?? ($temp = $this->files->downloadStoredFileToTemp($file->path ?: $file->storage_path));
            abort_unless($path && is_file($path) && is_readable($path), 404);
            $mime = mime_content_type($path);
            if (! in_array($mime, self::TYPES, true)) {
                if ($temp) {
                    @unlink($temp);
                }
                abort(404);
            }
        }

        return response()->file($path, ['Content-Type' => $mime, 'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store', 'Cross-Origin-Resource-Policy' => 'same-origin'])
            ->setPrivate()->deleteFileAfterSend($temp !== null);
    }
}
