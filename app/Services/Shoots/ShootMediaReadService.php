<?php

namespace App\Services\Shoots;

use App\Jobs\GenerateWatermarkedImageJob;
use App\Jobs\ProcessImageJob;
use App\Models\Shoot;
use App\Models\ShootFile;
use App\Models\User;
use App\Services\ShootMediaStorageService;
use App\Services\ImageProcessingService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

class ShootMediaReadService
{
    public function __construct(
        protected ShootMediaStorageService $mediaStorageService,
        protected ShootFileAccessService $shootFileAccessService,
        protected ImageProcessingService $imageProcessingService,
        protected ShootAuthorizationSupport $authorizationSupport,
        protected ShootPaymentStatusSupport $paymentStatusSupport,
        protected ShootClientReleaseAccessService $shootClientReleaseAccessService,
        protected \App\Services\Media\MediaStorage $mediaStorage,
        protected ShootMediaMutationSupportService $mutationSupport
    ) {}

    public function previewFileResponse(ShootFile $file, bool $needsWatermark = false)
    {
        if ($needsWatermark) {
            $file = $this->ensureWatermarkedPreviewAvailable($file);
            $watermarkedPreviewPath = $file->watermarked_web_path
                ?? $file->watermarked_thumbnail_path
                ?? $file->watermarked_placeholder_path;

            if ($watermarkedPreviewPath) {
                $response = $this->buildPreviewResponseFromPath($watermarkedPreviewPath);
                if ($response) {
                    return $response;
                }
            }

            if ($file->shouldBeWatermarked()) {
                $this->queueWatermark($file);

                return response()->json([
                    'message' => 'Watermarked preview is being generated. Please retry in a few minutes.',
                    'code' => 'watermark_processing',
                ], 409);
            }

            return response()->json(['message' => 'File not available'], 404);
        }

        // R2-first: the preview route is already access-controlled, so redirect to
        // a short-lived presigned URL (safe for raw + locked media) once reads are
        // flipped. Local file serving remains a secondary fallback.
        if ($file->path && ($this->mediaStorage->readFromR2Enabled() || $this->mediaStorage->r2Only())) {
            $key = $this->mediaStorage->normalizeKey($file->path);
            if ($key && $this->mediaStorage->existsOnR2($key)) {
                return redirect($this->mediaStorage->temporaryUrl($key));
            }
        }

        $localPath = $this->shootFileAccessService->resolveLocalPath($file->path);
        if ($localPath && file_exists($localPath)) {
            $mimeType = mime_content_type($localPath) ?: 'image/jpeg';

            return $this->mediaStorage->localResponse($localPath, null, [
                'Content-Type' => $mimeType,
                'Cache-Control' => 'private, no-store',
            ]);
        }

        if ($file->url && Str::startsWith($file->url, 'http')) {
            return redirect($file->url);
        }

        return response()->json(['message' => 'File not available'], 404);
    }

    public function getFilesPayload(Shoot $shoot, Request $request): array
    {
        $this->authorizationSupport->ensureShootAccess($shoot, $request->user());
        $type = strtolower((string) $request->query('type', ''));
        $user = $request->user();
        if ($user && $this->authorizationSupport->hasRole($user, ['photographer', 'editor'])) {
            $shoot->loadMissing(['services.category', 'serviceItems.service']);
        }
        if ($type === 'raw' && $this->authorizationSupport->isClientUser($user)) {
            return ['data' => [], 'count' => 0];
        }
        $userId = $user ? $user->id : 'guest';
        $userRole = $user ? $user->role : 'guest';
        $customerCuration = $this->authorizationSupport->canManageCustomerMediaCuration($shoot, $user);
        $customerCurationRead = $customerCuration && $type !== 'raw';
        $assignedRepExtraRead = $customerCurationRead && ! $this->authorizationSupport->isClientUser($user);
        $includeHidden = $request->boolean('include_hidden') && $customerCuration;
        $filesUpdatedAt = (string) $shoot->files()->max('updated_at');
        $serviceItemsUpdatedAt = (string) $shoot->serviceItems()->max('updated_at');
        // Shared per-shoot revision (bumped by mutations including rename /
        // mark-as / delete) so rapid successive changes and all authorized
        // viewers miss stale 30s entries. Saved `filename` remains the
        // authoritative display field in each file payload.
        $mediaRevision = $this->mutationSupport->currentMediaRevision($shoot);
        $cacheKey = 'shoot_files_'.$shoot->id.'_'.$type.'_'.$userId.'_'.$userRole.'_'.md5(
            implode('|', [
                (string) $shoot->updated_at,
                $filesUpdatedAt,
                $serviceItemsUpdatedAt,
                (string) $shoot->payment_status,
                (int) $shoot->require_full_payment_before_downloads,
                (int) $this->shootClientReleaseAccessService->fullPaymentDownloadsLocked($shoot),
                (string) $shoot->delivery_status,
                (string) $mediaRevision,
                $includeHidden ? 'curation_hidden' : 'visible_only',
                md5((string) $shoot->admin_issue_notes),
            ])
        );

        // Staff keep the short authorized cache. Clients may also cache: the key
        // already includes payment/delivery/file mtimes, so paywall and release
        // flips invalidate within the same 30s window without sync preview work.
        $canCache = ! $this->authorizationSupport->hasRole($user, ['editor']);
        $cacheStoreKey = ($this->authorizationSupport->canManageShootOperations($user) ? 'authorized_v2_' : 'client_v1_').$cacheKey;
        $cached = $canCache ? Cache::get($cacheStoreKey) : null;
        if ($cached !== null) {
            return ['data' => $cached, 'media_revision' => $mediaRevision, 'unassigned_count' => app(ShootMediaServiceAssignment::class)->canAssign($shoot, $user) ? $shoot->files()->whereNull('shoot_service_id')->count() : 0];
        }

        Log::debug('getFiles called', [
            'shoot_id' => $shoot->id,
            'user_id' => $userId,
            'user_role' => $userRole,
            'type' => $type,
        ]);

        $filesQuery = $shoot->files()->orderBy('sort_order', 'asc')->orderBy('created_at', 'desc');
        $isClientUser = $this->authorizationSupport->isClientUser($user);
        if ($isClientUser && ! $includeHidden) {
            $filesQuery->where(function ($query) {
                $query->where('is_hidden', false)->orWhereNull('is_hidden');
            });
        }
        // Staff-hidden media never reaches client-side viewers, curation view included.
        if ($this->authorizationSupport->withholdsClientHiddenMedia($user)) {
            $filesQuery->where(function ($query) {
                $query->where('is_client_hidden', false)->orWhereNull('is_client_hidden');
            });
        }

        if ($isClientUser) {
            $filesQuery->whereIn('workflow_stage', [ShootFile::STAGE_COMPLETED, ShootFile::STAGE_VERIFIED]);
        } elseif ($type === 'raw') {
            $filesQuery->where(function ($query) {
                $query->where('workflow_stage', ShootFile::STAGE_TODO)->orWhereNull('workflow_stage');
            });
        } elseif ($type === 'edited') {
            $filesQuery->whereIn('workflow_stage', [ShootFile::STAGE_COMPLETED, ShootFile::STAGE_VERIFIED]);
        }

        $files = $filesQuery->get();
        if ($type === 'raw') {
            $files = $files->filter(fn (ShootFile $file) => $file->isRequiredForEditing())->values();
        }
        if ($user && $user->role === 'photographer' && ! $customerCurationRead) {
            $files = $this->filterFilesForPhotographer($files, $shoot, $user);
        }
        $files = $files->filter(fn (ShootFile $file) => $customerCurationRead
            ? (((! $file->is_hidden || $includeHidden) && $this->authorizationSupport->isCustomerCuratableFile($file))
                || ($assignedRepExtraRead && $this->isSafeVisibleExtraFile($file))
                || ($this->authorizationSupport->hasRole($user, ['photographer', 'editor']) && $this->authorizationSupport->canInteractWithShootMediaFile($shoot, $file, $user)))
            : $this->authorizationSupport->canViewShootMediaFile($shoot, $file, $user))->values();
        if ($type === 'edited') {
            $files = $files
                ->reject(fn (ShootFile $file) => $this->authorizationSupport->isRawCameraFile($file))
                ->values();
        }

        $mediaUrls = $this->resolveMediaUrls($files);
        $needsWatermark = $this->needsWatermark($shoot, $user);

        // List reads must stay fast: never sync-generate optimized/floorplan/
        // watermark previews here (was ~147s for 129 client edited files).
        // Queue missing work and serve whatever paths already exist.
        $allowSyncPreviewGeneration = false;

        $formattedFiles = $files->map(function (ShootFile $file) use ($shoot, $user, $mediaUrls, $needsWatermark, $allowSyncPreviewGeneration, $customerCuration) {
            $file->setRelation('shoot', $shoot);
            $fileNeedsWatermark = $needsWatermark
                && $this->shootClientReleaseAccessService->isFileReleaseLocked($shoot, $file, $user);

            return $this->formatFileSafely($file, $mediaUrls, $fileNeedsWatermark, $allowSyncPreviewGeneration, $customerCuration);
        })->values()->all();

        if ($canCache) {
            Cache::put($cacheStoreKey, $formattedFiles, now()->addSeconds(30));
        }

        return [
            'data' => $formattedFiles,
            'unassigned_count' => app(ShootMediaServiceAssignment::class)->canAssign($shoot, $user) ? $shoot->files()->whereNull('shoot_service_id')->count() : 0,
            'count' => count($formattedFiles),
            'media_revision' => $mediaRevision,
        ];
    }

    /** Extras enter TODO, but assigned reps retain their existing safe, visible read access. */
    private function isSafeVisibleExtraFile(ShootFile $file): bool
    {
        return ! $file->is_hidden && $file->isExtra()
            && strtolower((string) $file->media_type) !== 'raw'
            && ! $this->authorizationSupport->isRawCameraFile($file)
            && ! $file->isBlockedFromDelivery() && ! $file->isIguideOfflinePackage();
    }

    public function listMediaPayload(Shoot $shoot, string $type, ?User $user = null): array
    {
        $this->authorizationSupport->ensureShootAccess($shoot, $user);
        if ($this->authorizationSupport->isClientUser($user)) {
            $request = Request::create('/', 'GET', ['type' => $type]);
            $request->setUserResolver(fn () => $user);
            $payload = $this->getFilesPayload($shoot, $request);

            return ['data' => $payload['data'], 'counts' => ['edited_photo_count' => count($payload['data'])]];
        }
        if ($user && $user->role === 'editor') {
            $filesPayload = $this->getEditorScopedMediaPayload($shoot, $type, $user);

            return [
                'data' => $filesPayload,
                'counts' => $this->mediaCounts($shoot),
            ];
        }

        if ($user && $user->role === 'photographer') {
            $filesPayload = $this->getPhotographerScopedMediaPayload($shoot, $type, $user);

            return [
                'data' => $filesPayload,
                'counts' => $this->mediaCounts($shoot),
            ];
        }

        $request = Request::create('/', 'GET', ['type' => $type]);
        $request->setUserResolver(fn () => $user);
        $files = $this->getFilesPayload($shoot, $request)['data'];
        $files = array_values(array_filter($files, static fn (array $file) => match (strtolower($type)) {
            'extra' => (bool) ($file['is_extra'] ?? false),
            'archive' => ($file['workflow_stage'] ?? null) === ShootFile::STAGE_ARCHIVED,
            default => true,
        }));
        return [
            'data' => array_map(static fn (array $file) => array_merge($file, [
                'name' => $file['filename'],
                'size' => $file['file_size'] ?? 0,
                'modified' => $file['uploaded_at'] ?? $file['created_at'] ?? null,
                'mime_type' => $file['file_type'] ?? 'application/octet-stream',
                'thumbnail_link' => $file['thumbnail_url'] ?? $file['url'] ?? null,
            ]), $files),
            'counts' => $this->mediaCounts($shoot),
        ];
    }

    /**
     * Media counters for a shoot.
     *
     * `expected_raw_count` is derived from the service items on every read rather
     * than read from the shoot column. The stored copy was computed as
     * expected_final_count x bracket_mode and, because expected_final_count is
     * never populated, sat at 0 on every shoot in production. Deriving also handles
     * a shoot whose services were captured at different bracket sizes, which a
     * single shoot-wide multiplication cannot represent.
     *
     * The key name is kept so existing clients need no contract change.
     */
    private function mediaCounts(Shoot $shoot): array
    {
        $scoped = $this->authorizationSupport->scopedMediaCounts($shoot, auth()->user());
        if ($scoped !== null) {
            return $scoped;
        }

        return [
            'raw_photo_count' => $shoot->raw_photo_count,
            'edited_photo_count' => $this->authorizationSupport->clientVisibleEditedPhotoCount($shoot, auth()->user()) ?? $shoot->edited_photo_count,
            'extra_photo_count' => $shoot->extra_photo_count,
            'expected_raw_count' => app(BracketModeResolver::class)->expectedRawForShoot($shoot),
            'expected_final_count' => $shoot->expected_final_count,
            'raw_missing_count' => $shoot->raw_missing_count,
            'edited_missing_count' => $shoot->edited_missing_count,
            // Legacy shoot-wide value, retained for compatibility. Per-service
            // bracket state is on each service item.
            'bracket_mode' => $shoot->bracket_mode,
        ];
    }

    /**
     * Format a freshly accepted upload with the same contract used by gallery reads.
     * A broken rendition must remain a per-file state and must never turn the whole
     * successful batch into a 500 response.
     */
    public function formatUploadedFile(ShootFile $file): array
    {
        try {
            $mediaUrls = $this->resolveMediaUrls(collect([$file]));
        } catch (\Throwable $exception) {
            $mediaUrls = [];
            Log::warning('Accepted media URLs could not be resolved.', [
                'shoot_id' => $file->shoot_id,
                'shoot_file_id' => $file->id,
                'exception' => $exception::class,
            ]);
        }

        return $this->formatFileSafely($file->fresh() ?? $file, $mediaUrls, false);
    }

    public function resolveBulkDownloadUrls(Shoot $shoot, array $fileIds): array
    {
        // The client downloads these URLs in the order we return them, so they
        // must follow the delivery order rather than primary-key order.
        $files = $shoot->files()->whereIn('id', $fileIds)->inDeliveryOrder()->get();

        $actor = auth()->user();
        return $files->map(fn (ShootFile $file) => $this->authorizationSupport->canVideoEditorReadFinalImage($shoot, $file, $actor)
            ? \App\Http\Controllers\API\VideoEditorReferenceMediaController::fileUrl($file, $actor, true)
            : $this->shootFileAccessService->resolveFileUrl($file))
            ->filter()
            ->values()
            ->all();
    }

    protected function getEditorScopedMediaPayload(Shoot $shoot, string $type, User $user): array
    {
        $shoot->loadMissing(['services.category', 'serviceItems.service']);
        $normalizedType = strtolower($type);
        $filesQuery = $shoot->files()->orderBy('sort_order', 'asc')->orderBy('created_at', 'desc');

        if ($normalizedType === 'raw') {
            $filesQuery->where(function ($query) {
                $query->where('workflow_stage', ShootFile::STAGE_TODO)->orWhereNull('workflow_stage');
            });
        } elseif ($normalizedType === 'edited') {
            $filesQuery->whereIn('workflow_stage', [ShootFile::STAGE_COMPLETED, ShootFile::STAGE_VERIFIED]);
        }

        $files = $filesQuery->get()->filter(fn (ShootFile $file) =>
            $this->authorizationSupport->canViewShootMediaFile($shoot, $file, $user))->values();

        if ($normalizedType === 'raw') {
            $files = $files->filter(fn (ShootFile $file) => $file->isRequiredForEditing())->values();
        }

        if ($normalizedType === 'edited') {
            $files = $files
                ->reject(fn (ShootFile $file) => $this->authorizationSupport->isRawCameraFile($file))
                ->values();
        }

        $mediaUrls = $this->resolveMediaUrls($files);

        return $files->map(function (ShootFile $file) use ($mediaUrls, $shoot) {
            $file->setRelation('shoot', $shoot);
            return $this->formatFileSafely($file, $mediaUrls, false);
        })->values()->all();
    }

    protected function getPhotographerScopedMediaPayload(Shoot $shoot, string $type, User $user): array
    {
        $normalizedType = strtolower($type);
        $filesQuery = $shoot->files()->orderBy('sort_order', 'asc')->orderBy('created_at', 'desc');

        if ($normalizedType === 'raw') {
            $filesQuery->where(function ($query) {
                $query->where('workflow_stage', ShootFile::STAGE_TODO)->orWhereNull('workflow_stage');
            });
        } elseif ($normalizedType === 'edited') {
            $filesQuery->whereIn('workflow_stage', [ShootFile::STAGE_COMPLETED, ShootFile::STAGE_VERIFIED]);
        }

        $files = $this->filterFilesForPhotographer($filesQuery->get(), $shoot, $user);

        if ($normalizedType === 'raw') {
            $files = $files->filter(fn (ShootFile $file) => $file->isRequiredForEditing())->values();
        }

        if ($normalizedType === 'edited') {
            $files = $files
                ->reject(fn (ShootFile $file) => $this->authorizationSupport->isRawCameraFile($file))
                ->values();
        }

        $mediaUrls = $this->resolveMediaUrls($files);

        return $files->map(function (ShootFile $file) use ($mediaUrls) {
            return $this->formatFileSafely($file, $mediaUrls, false);
        })->values()->all();
    }

    protected function formatFileSafely(ShootFile $file, array $mediaUrls, bool $needsWatermark, bool $allowSyncPreviewGeneration = true, ?bool $customerCuration = null): array
    {
        try {
            $data = $this->formatFile($file, $mediaUrls, $needsWatermark, $allowSyncPreviewGeneration);
        } catch (\Throwable $exception) {
            $correlationId = (string) Str::uuid();
            Log::warning('Media file could not be fully formatted.', [
                'shoot_id' => $file->shoot_id,
                'shoot_file_id' => $file->id,
                'correlation_id' => $correlationId,
                'exception' => $exception::class,
            ]);

            $data = [
                'id' => $file->id,
                'shoot_id' => $file->shoot_id,
                'shoot_service_id' => $file->shoot_service_id,
                'shootServiceId' => $file->shoot_service_id,
                'filename' => $file->filename ?? $file->stored_filename ?? 'unknown',
                'workflow_stage' => $file->workflow_stage,
                'workflowStage' => $file->workflow_stage,
                'file_size' => $file->file_size,
                'fileSize' => $file->file_size,
                'media_type' => $file->media_type,
                'is_ai_edited' => (bool) $file->is_ai_edited,
                'isAiEdited' => (bool) $file->is_ai_edited,
                'media_state' => 'preview_unavailable',
                'media_error' => 'Preview formatting is temporarily unavailable.',
                'correlation_id' => $correlationId,
            ];
        }

        $data['content_version'] = (int) ($file->content_version ?: 1);
        $data['gallery_edit_preset'] = $file->galleryEditPreset();
        $actor = auth()->user();
        if ($actor && in_array($file->workflow_stage, [null, ShootFile::STAGE_TODO], true)
            && ! $this->authorizationSupport->isClientUser($actor)) {
            $data['uploaded_by'] = $file->uploaded_by;
            $data['reference_only'] = (bool) data_get($file->metadata, 'reference_only');
            $data['source_file_id'] = $file->source_file_id;
        }
        if ($file->shoot) {
            $data['has_open_request'] = app(ShootEditorRequestAccess::class)->hasOpenRequest($file->shoot, $file);
        }
        if ($actor && $file->shoot) {
            // These rows have already passed their existing actor/file read
            // policy. Customer curation adds only pure scope/safety checks;
            // avoid re-querying staff editing assignments for every flag.
            $customerActor = $this->authorizationSupport->isCustomerMediaCurator($actor);
            $contractorAccess = $this->authorizationSupport->hasRole($actor, ['photographer', 'editor'])
                && $this->authorizationSupport->canInteractWithShootMediaFile($file->shoot, $file, $actor);
            $curation = $customerCuration ?? $this->authorizationSupport->canManageCustomerMediaCuration($file->shoot, $actor);
            $data['can_manage_visibility'] = $customerActor
                ? ($contractorAccess || ($curation && $this->authorizationSupport->isCustomerCuratableFile($file)))
                : true;
            $data['can_set_hero'] = $customerActor
                ? ($contractorAccess || ($curation && $this->authorizationSupport->isClientHeroEligibleFile($file)))
                : $this->authorizationSupport->hasRole($actor, ['admin', 'superadmin', 'editing_manager', 'photographer', 'editor']);
            $data['media_curation_scope'] = $contractorAccess ? 'contractor' : ($customerActor ? ($data['can_manage_visibility'] ? 'customer' : null) : 'staff');
            if ($file->is_hidden && $data['media_curation_scope'] === 'customer') {
                $preview = URL::temporarySignedRoute('api.public.shoot-media.curation-preview', now()->addMinutes(15),
                    ['shoot' => $file->shoot_id, 'file' => $file->id, 'viewer' => $actor->id]);
                foreach (['url', 'thumbnail_url', 'thumb_url', 'thumb', 'grid_url', 'web_url', 'medium_url', 'medium', 'large_url', 'large', 'placeholder_url', 'watermarked_thumbnail_path', 'watermarked_web_path', 'watermarked_placeholder_path'] as $key) $data[$key] = $preview;
                foreach (['original_url', 'original', 'path', 'provider_source_url', 'providerSourceUrl', 'thumbnail_path', 'web_path', 'placeholder_path', 'watermarked_storage_path'] as $key) $data[$key] = null;
                unset($data['preview_images'], $data['previewImages']);
                $data['can_download'] = false;
            }
            // Desktop + mobile viewer/lightbox trust this server flag. Editing
            // managers may delete before and after delivery; editors stay gated
            // by ShootMediaDeletionPolicy (own video lane / review boundary).
            $data['can_delete'] = app(ShootMediaDeletionPolicy::class)->allows($file->shoot, $file, $actor);
            if ($this->authorizationSupport->hasRole($actor, ['editor'])) {
                $data['can_interact'] = $contractorAccess;
                // Secondary rep roles keep the customer curation and release
                // flags resolved above; reference access adds no write rights.
                if (! $customerActor) {
                    $data['can_manage_visibility'] = $contractorAccess;
                    $data['can_set_hero'] = $contractorAccess;
                }
                if ($this->authorizationSupport->canVideoEditorReadFinalImage($file->shoot, $file, $actor)) {
                    $preview = \App\Http\Controllers\API\VideoEditorReferenceMediaController::fileUrl($file, $actor);
                    $original = \App\Http\Controllers\API\VideoEditorReferenceMediaController::fileUrl($file, $actor, true);
                    foreach (['url', 'thumbnail_url', 'thumb_url', 'thumb', 'grid_url', 'web_url', 'medium_url', 'medium', 'large_url', 'large', 'placeholder_url'] as $key) $data[$key] = $preview;
                    foreach (['original_url', 'original'] as $key) $data[$key] = $original;
                    foreach (['path', 'storage_path', 'provider_source_url', 'providerSourceUrl', 'thumbnail_path', 'web_path', 'placeholder_path', 'watermarked_storage_path', 'watermarked_web_path', 'watermarked_thumbnail_path', 'watermarked_placeholder_path'] as $key) $data[$key] = null;
                    unset($data['preview_images'], $data['previewImages']);
                    if (! $contractorAccess) {
                        unset($data['source_file_id'], $data['ai_editing_metadata'], $data['aiEditingMetadata']);
                    }
                }
            }
        }

        if ($file->shoot) $data = array_merge($data, app(ShootMediaDownloadCapability::class)->forFile($file->shoot, $file, $actor));
        return $data;
    }

    /** A hidden curation card may show derived previews, never its original. */
    public function curationPreviewFileResponse(ShootFile $file, bool $needsWatermark): \Symfony\Component\HttpFoundation\Response
    {
        $paths = $needsWatermark
            ? [$file->watermarked_web_path, $file->watermarked_thumbnail_path, $file->watermarked_placeholder_path]
            : [$file->web_path, $file->thumbnail_path, data_get($file->metadata, 'preview_images.0')];
        $sourceKeys = array_filter(array_map(fn ($path) => $this->previewPathKey($path),
            [$file->path, $file->storage_path, $file->url, data_get($file->metadata, 'original_url')]));
        foreach ($paths as $path) {
            // A video/PDF web path or a legacy original reused as its thumbnail
            // must not turn the curation preview into an original download.
            $key = $this->previewPathKey($path);
            if (! $key || ! preg_match('/\.(?:jpe?g|png|webp|gif)$/i', $key) || in_array($key, $sourceKeys, true)) continue;
            if ($response = $this->buildPreviewResponseFromPath($path)) {
                $response->headers->set('Cache-Control', 'private, no-store');
                return $response;
            }
        }

        return response()->json(['message' => 'A safe preview is not available yet.'], 409);
    }

    private function previewPathKey(?string $path): ?string
    {
        if (! $path) return null;
        $key = ltrim(parse_url($path, PHP_URL_PATH) ?: $path, '/');
        $key = preg_replace('#^api/public/shoot-media/file/#', '', $key);
        return $this->mediaStorage->normalizeKey($key);
    }

    protected function filterFilesForPhotographer(Collection $files, Shoot $shoot, User $user): Collection
    {
        return $files
            ->filter(fn (ShootFile $file) => $this->authorizationSupport->canPhotographerAccessFile($shoot, $file, $user))
            ->values();
    }

    protected function resolveMediaUrls($files): array
    {
        return [];
    }

    protected function needsWatermark(Shoot $shoot, ?User $user): bool
    {
        if ($shoot->require_full_payment_before_downloads) {
            return $this->shootClientReleaseAccessService->isClientReleaseLocked($shoot, $user);
        }

        $isClient = $this->authorizationSupport->isClientUser($user);
        $paymentStatus = $shoot->payment_status;
        if (! $paymentStatus || $paymentStatus === 'pending') {
            $paymentStatus = $this->paymentStatusSupport->calculatePaymentStatus(
                (float) ($shoot->total_paid ?? 0),
                (float) ($shoot->total_quote ?? 0)
            );
        }

        return $isClient && ! $shoot->bypass_paywall && $paymentStatus !== 'paid';
    }

    protected function formatFile(ShootFile $file, array $mediaUrls, bool $needsWatermark, bool $allowSyncPreviewGeneration = true): array
    {
        if ($allowSyncPreviewGeneration) {
            $file = $this->ensureFloorplanPreviewForRead($file);
        } elseif (strtolower((string) $file->media_type) === 'floorplan') {
            $this->queueFloorplanPreviewIfMissing($file);
        }
        $needsWatermark = $needsWatermark && $file->shouldBeWatermarked();
        $url = null;
        $thumbUrl = null;
        $gridUrl = null;
        $mediumUrl = null;
        $largeUrl = null;
        $originalUrl = null;
        $webUrl = null;
        $placeholderUrl = null;
        // List payloads skip remote exists probes; stored paths are trusted and
        // served. Missing objects surface as per-asset 404s rather than blocking
        // the entire gallery response for minutes.
        $trustStoredPaths = ! $allowSyncPreviewGeneration;

        if ($needsWatermark) {
            if ($allowSyncPreviewGeneration) {
                $file = $this->ensureWatermarkedPreviewAvailable($file);
            }
            $thumbUrl = $this->resolvePreviewPath($file->watermarked_thumbnail_path ?? $file->watermarked_placeholder_path, $trustStoredPaths);
            $mediumUrl = $this->resolvePreviewPath(
                $file->watermarked_web_path ?? $file->watermarked_thumbnail_path ?? $file->watermarked_placeholder_path,
                $trustStoredPaths
            );
            $webUrl = $mediumUrl;
            $largeUrl = $mediumUrl;
            // Watermarked media has no separate grid rendition; the watermarked
            // web image is the sharpest thing we may serve.
            $gridUrl = $mediumUrl;
            $url = $mediumUrl ?? $thumbUrl;
            $originalUrl = $url;
            $placeholderUrl = $this->resolvePreviewPath($file->watermarked_placeholder_path, $trustStoredPaths);

            if (! $thumbUrl && ! $mediumUrl && $file->shouldBeWatermarked()) {
                $this->queueWatermark($file);
            }
        } else {
            if ($this->shouldQueueRawPreviewRefresh($file)) {
                $this->queueRawPreviewRefresh($file);
            }

            if ($this->shouldGenerateOptimizedPreview($file)) {
                if ($allowSyncPreviewGeneration) {
                    $this->shootFileAccessService->generateOptimizedVersions($file);
                    $file->refresh();
                } else {
                    $this->queueOptimizedPreviewGeneration($file);
                }
            }

            $originalUrl = $mediaUrls[$file->id] ?? $this->shootFileAccessService->resolveFileUrl($file, ! $trustStoredPaths);
            if (! $originalUrl && $this->isVideoFile($file)) {
                $originalUrl = url('/api/shoots/'.$file->shoot_id.'/files/'.$file->id.'/preview');
            }
            $thumbUrl = $this->resolvePreviewPath($file->thumbnail_path ?? $file->placeholder_path, $trustStoredPaths);
            $webUrl = $this->resolvePreviewPath($file->web_path, $trustStoredPaths);
            // The grid rendition (600px, Lanczos + unsharp) is what every card
            // and tile loads; it falls back to `web` for files processed before
            // it existed, which is heavier but never soft.
            $gridUrl = $this->resolvePreviewPath($file->grid_path ?? null, $trustStoredPaths) ?? $webUrl;
            $mediumUrl = $webUrl;
            $largeUrl = $webUrl;
            $placeholderUrl = $this->resolvePreviewPath($file->placeholder_path, $trustStoredPaths);

            if (! $webUrl && $this->shouldGenerateOptimizedPreview($file)) {
                if ($allowSyncPreviewGeneration) {
                    $generated = $this->shootFileAccessService->generateOptimizedVersions($file);
                    if (! empty($generated)) {
                        $file->refresh();
                        $thumbUrl = $this->resolvePreviewPath(
                            $generated['thumbnail'] ?? $file->thumbnail_path ?? $file->placeholder_path
                        );
                        $webUrl = $this->resolvePreviewPath($generated['web'] ?? $file->web_path);
                        $mediumUrl = $webUrl;
                        $largeUrl = $webUrl;
                        $placeholderUrl = $this->resolvePreviewPath($generated['placeholder'] ?? $file->placeholder_path);
                    }
                } else {
                    $this->queueOptimizedPreviewGeneration($file);
                }
            }

            $url = $webUrl ?? $thumbUrl ?? $placeholderUrl ?? $originalUrl;

            if (! $thumbUrl) {
                $thumbUrl = $webUrl ?? $placeholderUrl ?? $originalUrl;
            }
        }

        $fileData = [
            'id' => $file->id,
            'shoot_id' => $file->shoot_id,
            'shoot_service_id' => $file->shoot_service_id,
            'shootServiceId' => $file->shoot_service_id,
            'filename' => $file->filename ?? $file->stored_filename ?? 'unknown',
            'stored_filename' => $file->stored_filename,
            'content_version' => $file->content_version,
            'source_file_id' => $file->source_file_id,
            'url' => $url,
            'path' => $needsWatermark ? null : $file->path,
            'file_type' => $file->file_type ?? $file->mime_type,
            'fileType' => $file->file_type ?? $file->mime_type,
            'workflow_stage' => $file->workflow_stage,
            'workflowStage' => $file->workflow_stage,
            'is_extra' => $file->isExtra(),
            'isExtra' => $file->isExtra(),
            'required_for_editing' => $file->isRequiredForEditing(),
            'requiredForEditing' => $file->isRequiredForEditing(),
            // Virus-scan state machine (Req 14/15). Surfaced on every file payload so
            // the admin Dashboard can render a scan-status badge and gate the retry
            // control (Req 15.5/15.8). Values are the four canonical scan_status
            // strings (`quarantined`/`clean`/`infected`/`failed`); the frontend
            // maps `quarantined` to a "scanning" label.
            'scan_status' => $file->scan_status,
            'scanStatus' => $file->scan_status,
            'is_cover' => $file->is_cover ?? false,
            'is_favorite' => $file->is_favorite ?? false,
            'file_size' => $file->file_size,
            'fileSize' => $file->file_size,
            'sort_order' => $file->sort_order ?? 0,
            'bracket_group' => $file->bracket_group,
            'sequence' => $file->sequence,
            'is_hidden' => $file->is_hidden ?? false,
            // Staff-only marking; client-side viewers never receive these rows.
            'is_client_hidden' => $file->isClientHidden(),
            'isClientHidden' => $file->isClientHidden(),
            'media_type' => $file->media_type,
            'download_asset_type' => app(ShootDownloadAssetClassifier::class)->type($file),
            // Requested post-capture treatment (virtual staging / green grass /
            // twilight), independent of media_type so a treated frame still reads as
            // a raw of its booked service. Null when none was asked for.
            'treatment' => $file->treatment ?? null,
            // Which provider ingested this file ('iguide' / 'cubicasa'), or null
            // for anything a person uploaded. Provider deliverables carry no
            // shoot_service_id because they are not captured against a booked
            // execution row, so this is the only attribution the gallery has for
            // grouping them. Only this one key is lifted out of `metadata`;
            // the rest of that column is internal.
            'media_source' => is_array($file->metadata) && isset($file->metadata['source'])
                ? (string) $file->metadata['source']
                : null,
            'mediaSource' => is_array($file->metadata) && isset($file->metadata['source'])
                ? (string) $file->metadata['source']
                : null,
            // Provider-side identity for an ingested deliverable. The gallery also
            // receives the provider's raw floorplan list off the shoot, and needs
            // these to recognise that a list entry has already been ingested as a
            // file so the same floorplan is not shown twice. Named distinctly from
            // the `original_url` above, which is this system's resolved file URL.
            'provider_asset_key' => $this->providerAssetKey($file),
            'providerAssetKey' => $this->providerAssetKey($file),
            'provider_source_url' => ! $needsWatermark && is_array($file->metadata) && isset($file->metadata['original_url'])
                ? (string) $file->metadata['original_url']
                : null,
            'providerSourceUrl' => ! $needsWatermark && is_array($file->metadata) && isset($file->metadata['original_url'])
                ? (string) $file->metadata['original_url']
                : null,
            // AI editing provenance so the Media tabs can tag results produced by
            // the AI Editing workspace (fal.ai / Autoenhance) with an "AI" badge.
            'is_ai_edited' => (bool) $file->is_ai_edited,
            'isAiEdited' => (bool) $file->is_ai_edited,
            'ai_editing_job_id' => $file->ai_editing_job_id,
            'aiEditingJobId' => $file->ai_editing_job_id,
            'ai_editing_metadata' => $needsWatermark ? null : $file->ai_editing_metadata,
            'aiEditingMetadata' => $needsWatermark ? null : $file->ai_editing_metadata,
            'thumbnail_path' => $needsWatermark ? null : $file->thumbnail_path,
            'web_path' => $needsWatermark ? null : $file->web_path,
            'placeholder_path' => $needsWatermark ? null : $file->placeholder_path,
            'uses_watermark' => $needsWatermark,
            'processed_at' => $file->processed_at,
            'processing_failed_at' => $file->processing_failed_at?->toIso8601String(),
            'created_at' => $file->created_at?->toIso8601String(),
            'uploaded_at' => $file->uploaded_at?->toIso8601String() ?? $file->created_at?->toIso8601String(),
        ];

        if ($needsWatermark) {
            $fileData['watermarked_storage_path'] = $file->watermarked_storage_path;
            $fileData['watermarked_thumbnail_path'] = $thumbUrl;
            $fileData['watermarked_web_path'] = $webUrl;
            $fileData['watermarked_placeholder_path'] = $placeholderUrl;
        }

        foreach ([
            'thumbnail_url' => $thumbUrl,
            'thumb_url' => $thumbUrl,
            'thumb' => $thumbUrl,
            'grid_url' => $gridUrl ?? null,
            'web_url' => $webUrl,
            'medium_url' => $mediumUrl,
            'medium' => $mediumUrl,
            'large_url' => $largeUrl,
            'large' => $largeUrl,
            'placeholder_url' => $placeholderUrl,
            'original_url' => $originalUrl,
            'original' => $originalUrl,
        ] as $key => $value) {
            if ($value) {
                $fileData[$key] = $value;
            }
        }

        $comments = $this->extractComments($file);
        $latestComment = ! empty($comments) ? $comments[count($comments) - 1] : null;
        if (! empty($comments)) {
            $fileData['comments'] = $comments;
            $fileData['comment_count'] = count($comments);
            $fileData['latest_comment'] = $latestComment;
        }

        if (is_array($file->metadata)) {
            foreach (['width', 'height', 'captured_at'] as $key) {
                if (array_key_exists($key, $file->metadata)) {
                    $fileData[$key] = $file->metadata[$key];
                }
            }

            // Floorplan PDF page previews (generated by FloorplanPreviewService). Surface
            // resolved URLs so the UI can show each page image and offer image downloads,
            // while `original_url` still points at the source PDF for the PDF download.
            if (! $needsWatermark && ! $file->isBlockedFromDelivery() && ! empty($file->metadata['preview_images']) && is_array($file->metadata['preview_images'])) {
                $previewUrls = [];
                foreach ($file->metadata['preview_images'] as $previewPath) {
                    $resolved = is_string($previewPath) ? $this->resolvePreviewPath($previewPath, $trustStoredPaths) : null;
                    // Keep page positions stable for the guarded, one-based JPG download.
                    $previewUrls[] = $resolved;
                }
                if (! empty($previewUrls)) {
                    $fileData['preview_images'] = $previewUrls;
                    $fileData['previewImages'] = $previewUrls;
                }
            }
        }

        return $fileData;
    }

    /**
     * The provider's own identifier for an ingested deliverable.
     *
     * Each ingestion job records its key under its own metadata name, so both are
     * checked rather than assuming one shape.
     */
    protected function providerAssetKey(ShootFile $file): ?string
    {
        if (! is_array($file->metadata)) {
            return null;
        }

        foreach (['iguide_asset_key', 'cubicasa_asset_key'] as $key) {
            if (! empty($file->metadata[$key])) {
                return (string) $file->metadata[$key];
            }
        }

        return null;
    }

    protected function ensureFloorplanPreviewForRead(ShootFile $file): ShootFile
    {
        if (strtolower((string) $file->media_type) !== 'floorplan') {
            return $file;
        }

        $metadata = is_array($file->metadata) ? $file->metadata : [];
        $hasPreviewImages = ! empty($metadata['preview_images']) && is_array($metadata['preview_images']);
        if ($file->web_path || $file->thumbnail_path || $hasPreviewImages) {
            return $file;
        }

        try {
            app(FloorplanPreviewService::class)->ensurePreview($file);
            $file->refresh();
        } catch (\Throwable $e) {
            Log::warning('Failed to ensure floorplan preview while formatting media payload', [
                'shoot_file_id' => $file->id,
                'error' => $e->getMessage(),
            ]);
        }

        return $file;
    }

    protected function ensureWatermarkedPreviewAvailable(ShootFile $file): ShootFile
    {
        if ($this->hasWatermarkedPreview($file) || ! $file->shouldBeWatermarked() || ! $this->canGenerateWatermarkedPreview($file)) {
            return $file;
        }

        try {
            $freshFile = $file->fresh();
            if (! $freshFile) {
                return $file;
            }

            $watermarkJob = new GenerateWatermarkedImageJob($freshFile);
            $watermarkJob->handle($this->mediaStorageService);
            $file->refresh();
        } catch (\Throwable $e) {
            Log::warning('Failed to generate watermark synchronously for shoot media preview', [
                'file_id' => $file->id,
                'error' => $e->getMessage(),
            ]);
        }

        return $file;
    }

    protected function hasWatermarkedPreview(ShootFile $file): bool
    {
        return (bool) (
            $file->watermarked_web_path
            || $file->watermarked_thumbnail_path
            || $file->watermarked_placeholder_path
        );
    }

    protected function canGenerateWatermarkedPreview(ShootFile $file): bool
    {
        $mediaType = strtolower((string) ($file->media_type ?? ''));
        if (in_array($mediaType, ['image', 'photo', 'edited'], true)) {
            return true;
        }

        $mimeType = strtolower((string) ($file->file_type ?? $file->mime_type ?? ''));
        if (Str::startsWith($mimeType, 'image/')) {
            return true;
        }

        $filename = strtolower((string) ($file->filename ?? $file->stored_filename ?? $file->path ?? $file->storage_path ?? ''));

        return (bool) preg_match('/\.(jpg|jpeg|png|webp|gif|tif|tiff|heic|heif)$/i', $filename);
    }

    protected function isVideoFile(ShootFile $file): bool
    {
        $mediaType = strtolower((string) ($file->media_type ?? ''));
        if ($mediaType === 'video') {
            return true;
        }

        $mimeType = strtolower((string) ($file->file_type ?? $file->mime_type ?? ''));
        if (str_starts_with($mimeType, 'video/')) {
            return true;
        }

        $filename = strtolower((string) ($file->filename ?? $file->stored_filename ?? $file->path ?? $file->storage_path ?? ''));

        return (bool) preg_match('/\.(mp4|mov|m4v|avi|mkv|wmv|webm|mpg|mpeg|3gp)(?:$|[?#])/', $filename);
    }

    protected function extractComments(ShootFile $file): array
    {
        $metadata = is_array($file->metadata) ? $file->metadata : [];
        $comments = $metadata['comments'] ?? [];
        if (! is_array($comments)) {
            return [];
        }

        return collect($comments)
            ->filter(fn ($comment) => is_array($comment) && trim((string) ($comment['comment'] ?? '')) !== '')
            ->map(fn (array $comment) => [
                'author' => isset($comment['author']) ? (string) $comment['author'] : null,
                'comment' => trim((string) ($comment['comment'] ?? '')),
                'timestamp' => isset($comment['timestamp']) ? (string) $comment['timestamp'] : null,
            ])
            ->values()
            ->all();
    }

    protected function resolvePreviewPath(?string $path, bool $trustStoredPaths = false): ?string
    {
        if (! $path) {
            return null;
        }
        if (preg_match('/^https?:\/\//i', $path)) {
            return $this->mediaStorage->servingUrl($path) ?? $path;
        }

        $clean = ltrim($path, '/');
        if (Str::startsWith($clean, 'storage/')) {
            $clean = substr($clean, 8);
        }

        // Gallery list reads trust DB-stored keys and skip remote/local exists
        // probes (hundreds of HEADs were dominating client getFiles latency).
        if ($trustStoredPaths) {
            return $this->shootFileAccessService->resolvePublicStorageUrl($clean);
        }

        // Preview/derived assets resolve to the R2 CDN once reads are flipped.
        if ($this->mediaStorage->readFromR2Enabled() || $this->mediaStorage->r2Only()) {
            if ($this->mediaStorage->existsOnR2($clean)) {
                return $this->shootFileAccessService->resolvePublicStorageUrl($clean);
            }
            if ($this->mediaStorage->r2Only()) {
                return null;
            }
        }

        if ($this->mediaStorage->exists($clean)) {
            return $this->shootFileAccessService->resolvePublicStorageUrl($clean);
        }

        return null;
    }

    protected function buildPreviewResponseFromPath(?string $path)
    {
        if (! $path) {
            return null;
        }

        // R2-first: watermarked/derived previews are served from the CDN when reads
        // are flipped (cacheable, safe to expose), falling back to local streaming.
        if ($this->mediaStorage->readFromR2Enabled() || $this->mediaStorage->r2Only()) {
            $key = $this->mediaStorage->normalizeKey($path);
            if ($key && $this->mediaStorage->existsOnR2($key)) {
                return redirect($this->mediaStorage->publicUrl($key));
            }
        }

        $localPath = $this->shootFileAccessService->resolveLocalPath($path);
        if ($localPath && file_exists($localPath)) {
            $mimeType = mime_content_type($localPath) ?: 'image/jpeg';

            return $this->mediaStorage->localResponse($localPath, null, ['Content-Type' => $mimeType]);
        }

        if (preg_match('/^https?:\/\//i', $path)) {
            return redirect($path);
        }

        $resolvedUrl = $this->resolvePreviewPath($path);
        if ($resolvedUrl) {
            return redirect($resolvedUrl);
        }

        return null;
    }

    protected function queueWatermark(ShootFile $file): void
    {
        try {
            \App\Jobs\GenerateWatermarkedImageJob::dispatch($file->fresh())->onQueue('watermarks');
        } catch (\Exception $e) {
            Log::warning('Failed to queue watermark job', [
                'file_id' => $file->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    protected function shouldGenerateOptimizedPreview(ShootFile $file): bool
    {
        if (! $this->canGenerateOptimizedPreview($file)) {
            return false;
        }

        if ($file->processing_failed_at?->gt(now()->subMinutes(30))) {
            return false;
        }

        return empty($file->web_path) || empty($file->thumbnail_path);
    }

    protected function canGenerateOptimizedPreview(ShootFile $file): bool
    {
        if ($this->authorizationSupport->isRawCameraFile($file)) {
            return false;
        }

        $mimeType = strtolower((string) ($file->file_type ?? $file->mime_type ?? ''));
        if ($mimeType !== '' && ! Str::startsWith($mimeType, 'image/')) {
            return false;
        }

        $filename = strtolower((string) ($file->filename ?? $file->stored_filename ?? $file->path ?? ''));
        if ($filename === '') {
            return false;
        }

        return (bool) preg_match('/\.(jpg|jpeg|png|webp|gif|tif|tiff|heic|heif)$/i', $filename);
    }

    protected function shouldQueueRawPreviewRefresh(ShootFile $file): bool
    {
        if (! $this->authorizationSupport->isRawCameraFile($file)) {
            return false;
        }

        if ($file->processing_failed_at?->gt(now()->subMinutes(5))) {
            return false;
        }

        return $this->imageProcessingService->needsPreviewRegeneration($file);
    }

    protected function queueOptimizedPreviewGeneration(ShootFile $file): void
    {
        $cacheKey = 'optimized_preview_queue_'.$file->id;

        if (! Cache::add($cacheKey, true, now()->addMinutes(5))) {
            return;
        }

        try {
            ProcessImageJob::dispatch($file->fresh());
        } catch (\Exception $e) {
            Cache::forget($cacheKey);
            Log::warning('Failed to queue optimized preview generation', [
                'file_id' => $file->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    protected function queueFloorplanPreviewIfMissing(ShootFile $file): void
    {
        $metadata = is_array($file->metadata) ? $file->metadata : [];
        $hasPreviewImages = ! empty($metadata['preview_images']) && is_array($metadata['preview_images']);
        if ($file->web_path || $file->thumbnail_path || $hasPreviewImages) {
            return;
        }

        $cacheKey = 'floorplan_preview_queue_'.$file->id;
        if (! Cache::add($cacheKey, true, now()->addMinutes(5))) {
            return;
        }

        try {
            // ensurePreview is sync today; dispatch via afterResponse-safe call on a
            // worker by reusing ProcessImageJob when the file is image-like, else
            // best-effort async ensure on the next office/admin touch.
            dispatch(function () use ($file) {
                try {
                    app(FloorplanPreviewService::class)->ensurePreview($file->fresh() ?? $file);
                } catch (\Throwable $e) {
                    Log::warning('Async floorplan preview ensure failed', [
                        'shoot_file_id' => $file->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            })->afterResponse();
        } catch (\Exception $e) {
            Cache::forget($cacheKey);
            Log::warning('Failed to queue floorplan preview generation', [
                'file_id' => $file->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    protected function queueRawPreviewRefresh(ShootFile $file): void
    {
        $cacheKey = 'raw_preview_refresh_'.$file->id;

        if (! Cache::add($cacheKey, true, now()->addMinutes(5))) {
            return;
        }

        try {
            ProcessImageJob::dispatch($file->fresh());
        } catch (\Exception $e) {
            Cache::forget($cacheKey);
            Log::warning('Failed to queue RAW preview refresh', [
                'file_id' => $file->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
