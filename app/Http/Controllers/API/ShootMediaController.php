<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Shoot;
use App\Models\ShootFile;
use App\Models\ShootService;
use App\Services\Shoots\Actions\AssignHeroMediaAction;
use App\Services\Shoots\Actions\ChangeServiceBracketModeAction;
use App\Services\Shoots\Actions\DeleteShootMediaAction;
use App\Services\Shoots\Actions\DownloadSelectedShootFilesAction;
use App\Services\Shoots\Actions\DownloadShootMediaAction;
use App\Services\Shoots\Actions\DownloadShootMediaZipAction;
use App\Services\Shoots\Actions\FinalizeRawUploadAction;
use App\Services\Shoots\Actions\GenerateShootShareLinkAction;
use App\Services\Shoots\Actions\MoveShootFileToCompletedAction;
use App\Services\Shoots\Actions\ReorderShootMediaAction;
use App\Services\Shoots\Actions\RevokeShootShareLinkAction;
use App\Services\Shoots\Actions\ToggleShootFileExtraAction;
use App\Services\Shoots\Actions\UploadAlbumMediaAction;
use App\Services\Shoots\Actions\UploadShootFilesAction;
use App\Services\Shoots\ShootUploadBatchReservationService;
use App\Services\Shoots\Actions\VerifyShootFileAction;
use App\Services\Shoots\BracketModeResolver;
use App\Services\Shoots\ShootAlbumService;
use App\Services\Shoots\ShootAuthorizationSupport;
use App\Services\Shoots\ShootClientReleaseAccessService;
use App\Services\Shoots\ShootEditorDownloadService;
use App\Services\Shoots\ShootMediaInteractionService;
use App\Services\Shoots\ShootMediaReadService;
use App\Services\Shoots\ShootShareLinkReadService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class ShootMediaController extends Controller
{
    public function __construct(
        protected ShootAuthorizationSupport $shootAuthorizationSupport,
        protected ShootAlbumService $shootAlbumService,
        protected ShootClientReleaseAccessService $shootClientReleaseAccessService,
        protected ShootMediaReadService $shootMediaReadService,
        protected ShootMediaInteractionService $shootMediaInteractionService,
        protected ShootEditorDownloadService $shootEditorDownloadService,
        protected ShootShareLinkReadService $shootShareLinkReadService,
        protected UploadShootFilesAction $uploadShootFilesAction,
        protected ShootUploadBatchReservationService $shootUploadBatchReservationService,
        protected FinalizeRawUploadAction $finalizeRawUploadAction,
        protected MoveShootFileToCompletedAction $moveShootFileToCompletedAction,
        protected VerifyShootFileAction $verifyShootFileAction,
        protected ToggleShootFileExtraAction $toggleShootFileExtraAction,
        protected AssignHeroMediaAction $assignHeroMediaAction,
        protected ReorderShootMediaAction $reorderShootMediaAction,
        protected DeleteShootMediaAction $deleteShootMediaAction,
        protected DownloadShootMediaAction $downloadShootMediaAction,
        protected DownloadSelectedShootFilesAction $downloadSelectedShootFilesAction,
        protected UploadAlbumMediaAction $uploadAlbumMediaAction,
        protected DownloadShootMediaZipAction $downloadShootMediaZipAction,
        protected GenerateShootShareLinkAction $generateShootShareLinkAction,
        protected RevokeShootShareLinkAction $revokeShootShareLinkAction
    ) {}

    public function uploadFiles(Request $request, $shootId)
    {
        $shoot = Shoot::findOrFail($shootId);
        $user = $request->user();
        $shootServiceId = $request->filled('shoot_service_id')
            ? (int) $request->input('shoot_service_id')
            : null;

        if (! $this->shootAuthorizationSupport->canUploadShootMedia(
            $shoot,
            $user,
            (string) $request->input('upload_type', 'raw'),
            $shootServiceId
        )) {
            return $this->uploadForbiddenResponse();
        }

        $result = $this->uploadShootFilesAction->execute($request, $shoot, $user);

        return response()->json($result['payload'], $result['status']);
    }

    public function prepareUploadBatch(Request $request, Shoot $shoot)
    {
        $user = $request->user();
        if (! $user) {
            return response()->json([
                'error_type' => 'unauthenticated',
                'message' => 'Authentication required.',
            ], 401);
        }

        $validated = $request->validate([
            'upload_type' => ['required', 'string', 'in:raw,edited'],
            'upload_batch_id' => ['required', 'string', 'max:191'],
            'upload_batch_total' => ['required', 'integer', 'min:1', 'max:5000'],
            'shoot_service_id' => ['nullable', 'integer'],
            'bracket_mode' => ['nullable', 'integer', 'min:0', 'max:20'],
        ]);

        $shootServiceId = isset($validated['shoot_service_id']) ? (int) $validated['shoot_service_id'] : null;

        if (! $this->shootAuthorizationSupport->canUploadShootMedia(
            $shoot,
            $user,
            (string) $validated['upload_type'],
            $shootServiceId
        )) {
            return $this->uploadForbiddenResponse();
        }

        try {
            $result = $this->shootUploadBatchReservationService->prepare($shoot, $user, [
                'upload_type' => (string) $validated['upload_type'],
                'upload_batch_id' => (string) $validated['upload_batch_id'],
                'upload_batch_total' => (int) $validated['upload_batch_total'],
                'shoot_service_id' => $shootServiceId,
                'bracket_mode' => array_key_exists('bracket_mode', $validated) ? $validated['bracket_mode'] : null,
            ]);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $status = $exception->getStatusCode();
            $type = $status === 409 ? 'upload_batch_conflict' : 'invalid_upload_batch';

            return response()->json([
                'error_type' => $type,
                'message' => $exception->getMessage(),
                'success_count' => 0,
                'error_count' => 1,
            ], $status);
        }

        $batch = $result['batch'];

        return response()->json([
            'upload_batch_id' => $batch->upload_batch_id,
            'upload_batch_total' => (int) $batch->upload_batch_total,
            'upload_type' => $batch->upload_type,
            'shoot_service_id' => $batch->shoot_service_id,
            'bracket_mode' => $batch->bracket_mode,
            'reserved_offset' => (int) $batch->reserved_offset,
            'parallel_uploads' => (int) $batch->parallel_uploads,
        ], $result['created'] ? 201 : 200);
    }


    public function finalizeRawUpload(Request $request, $shootId)
    {
        $shoot = Shoot::findOrFail($shootId);
        $user = $request->user();

        if (! $user) {
            return response()->json([
                'error_type' => 'unauthenticated',
                'message' => 'Authentication required.',
            ], 401);
        }

        $allowedRoles = ['admin', 'superadmin', 'editing_manager', 'photographer'];
        if (! in_array($user->role, $allowedRoles, true)) {
            return response()->json([
                'error_type' => 'forbidden',
                'message' => 'You do not have permission to submit raw uploads for this shoot.',
            ], 403);
        }

        // Photographer may only submit their assigned shoot or service item; admin-like roles may submit any.
        if (
            $user->role === 'photographer'
            && (int) $shoot->photographer_id !== (int) $user->id
            && ! $shoot->serviceItems()->where('photographer_id', $user->id)->exists()
        ) {
            return response()->json([
                'error_type' => 'forbidden',
                'message' => 'This shoot is not assigned to you.',
            ], 403);
        }

        $result = $this->finalizeRawUploadAction->execute($shoot, $user);

        return response()->json($result['payload'], $result['status']);
    }

    public function finalizeEditedUpload(
        Request $request,
        $shootId,
        \App\Services\Shoots\Actions\FinalizeEditedUploadAction $action
    ) {
        $shoot = Shoot::findOrFail($shootId);
        $user = $request->user();

        if (! $user) {
            return response()->json([
                'error_type' => 'unauthenticated',
                'message' => 'Authentication required.',
            ], 401);
        }

        $allowedRoles = ['admin', 'superadmin', 'editing_manager', 'editor'];
        if (! in_array($user->role, $allowedRoles, true)) {
            return response()->json([
                'error_type' => 'forbidden',
                'message' => 'You do not have permission to submit edited uploads for this shoot.',
            ], 403);
        }

        $result = $action->execute($shoot, $user);

        return response()->json($result['payload'], $result['status']);
    }

    public function approveEditingReview(
        Request $request,
        $shootId,
        \App\Services\Shoots\Actions\ApproveEditingReviewAction $action
    ) {
        $shoot = Shoot::findOrFail($shootId);
        $user = $request->user();

        if (! $user) {
            return response()->json([
                'error_type' => 'unauthenticated',
                'message' => 'Authentication required.',
            ], 401);
        }

        $allowedRoles = ['admin', 'superadmin', 'editing_manager'];
        if (! in_array($user->role, $allowedRoles, true)) {
            return response()->json([
                'error_type' => 'forbidden',
                'message' => 'You do not have permission to approve edits for this shoot.',
            ], 403);
        }

        $result = $action->execute($shoot, $user);

        return response()->json($result['payload'], $result['status']);
    }

    public function moveFileToCompleted(Request $request, Shoot $shoot, ShootFile $file)
    {
        $this->shootAuthorizationSupport->ensureFileBelongsToShoot($shoot, $file);
        abort_unless($this->shootAuthorizationSupport->hasRole($request->user(), ['admin', 'superadmin', 'editing_manager', 'editor', 'photographer'])
            && $this->shootAuthorizationSupport->canInteractWithShootMediaFile($shoot, $file, $request->user()), 403, 'Forbidden');

        if (! $file->canMoveToCompleted()) {
            return response()->json([
                'message' => 'File cannot be moved to completed at this stage',
                'current_stage' => $file->workflow_stage,
            ], 400);
        }

        try {
            return response()->json($this->moveShootFileToCompletedAction->execute($shoot, $file, auth()->id()));
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to move file to completed folder',
                'error' => \App\Services\ApiErrorResponder::publicMessage($e),
            ], 500);
        }
    }

    public function verifyFile(Request $request, Shoot $shoot, ShootFile $file)
    {
        $this->shootAuthorizationSupport->ensureFileBelongsToShoot($shoot, $file);
        $this->shootAuthorizationSupport->ensureRole(['admin', 'superadmin', 'editing_manager'], $request->user());

        if (! $file->canVerify()) {
            return response()->json([
                'message' => 'File cannot be verified at this stage',
                'current_stage' => $file->workflow_stage,
            ], 400);
        }

        if (! $this->shootAuthorizationSupport->hasRole(auth()->user(), ['admin', 'superadmin', 'editing_manager'])) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        try {
            return response()->json($this->verifyShootFileAction->execute($request, $shoot, $file, auth()->user()));
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to verify file',
                'error' => \App\Services\ApiErrorResponder::publicMessage($e),
            ], 500);
        }
    }

    public function toggleFileExtra(Request $request, Shoot $shoot, ShootFile $file)
    {
        $user = auth()->user();
        $this->shootAuthorizationSupport->ensureFileBelongsToShoot($shoot, $file);

        $isAdmin = $this->shootAuthorizationSupport->hasRole($user, ['admin', 'superadmin', 'editing_manager']);
        $isAssignedPhotographer = $user
            && $this->shootAuthorizationSupport->hasRole($user, ['photographer'])
            && $this->shootAuthorizationSupport->canPhotographerAccessFile($shoot, $file, $user);

        if (! $isAdmin && ! $isAssignedPhotographer) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        return response()->json($this->toggleShootFileExtraAction->execute($request, $file));
    }

    public function favoriteMedia(Shoot $shoot, ShootFile $file)
    {
        $user = auth()->user();
        $this->shootAuthorizationSupport->ensureFileBelongsToShoot($shoot, $file);
        if (! $this->shootAuthorizationSupport->canInteractWithShootMediaFile($shoot, $file, $user)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        return response()->json($this->shootMediaInteractionService->toggleFavorite($file));
    }

    public function setCoverMedia(Shoot $shoot, ShootFile $file)
    {
        $user = auth()->user();
        $this->shootAuthorizationSupport->ensureFileBelongsToShoot($shoot, $file);
        $this->shootAuthorizationSupport->ensureShootAccess($shoot, $user);
        $customer = $this->shootAuthorizationSupport->isCustomerMediaCurator($user);
        if ($customer && ! $this->shootAuthorizationSupport->canManageCustomerMediaCuration($shoot, $user)
            && ! $this->shootAuthorizationSupport->hasRole($user, ['photographer', 'editor'])) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        if (! $this->shootAuthorizationSupport->canSetFileHero($shoot, $file, $user)) {
            return response()->json(['message' => 'Choose a visible, safe edited photo for the hero image.'], $customer ? 422 : 403);
        }
        $result = $this->assignHeroMediaAction->execute($shoot, $file, $user);
        if ($this->shootAuthorizationSupport->isClientUser($user)) {
            $result['file'] = ['id' => $file->id, 'is_cover' => true];
            if ($this->shootClientReleaseAccessService->isFileReleaseLocked($shoot, $file, $user)) {
                $result['hero_image'] = app(\App\Services\Shoots\ShootFileAccessService::class)->resolvePublicStorageUrl(
                    $file->watermarked_web_path ?: $file->watermarked_thumbnail_path ?: $file->watermarked_placeholder_path
                );
            }
        }

        return response()->json($result);
    }

    public function flagMedia(Request $request, Shoot $shoot, ShootFile $file)
    {
        $this->shootAuthorizationSupport->ensureFileBelongsToShoot($shoot, $file);
        if (
            ! $this->shootAuthorizationSupport->hasRole(auth()->user(), ['admin', 'superadmin', 'editing_manager', 'editor', 'photographer'])
            || ! $this->shootAuthorizationSupport->canInteractWithShootMediaFile($shoot, $file, auth()->user())
        ) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $request->validate([
            'reason' => 'nullable|string|max:500',
            'clear_flag' => 'nullable|boolean',
        ]);

        return response()->json($this->shootMediaInteractionService->flagMedia(
            $shoot,
            $file,
            $request->input('reason'),
            $request->boolean('clear_flag')
        ));
    }

    public function commentMedia(Request $request, Shoot $shoot, ShootFile $file)
    {
        $user = auth()->user();
        $this->shootAuthorizationSupport->ensureFileBelongsToShoot($shoot, $file);
        if (! $this->shootAuthorizationSupport->canInteractWithShootMediaFile($shoot, $file, $user)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        $request->validate([
            'comment' => 'required|string|max:1000',
        ]);

        return response()->json($this->shootMediaInteractionService->addComment(
            $file,
            $user?->name ?? 'User',
            $request->input('comment')
        ));
    }

    public function renameMedia(Request $request, Shoot $shoot, ShootFile $file)
    {
        $user = auth()->user();
        $this->shootAuthorizationSupport->ensureFileBelongsToShoot($shoot, $file);
        if (
            ! $this->shootAuthorizationSupport->hasRole($user, ['admin', 'superadmin', 'editing_manager', 'salesRep', 'editor', 'photographer'])
            || ! $this->shootAuthorizationSupport->canInteractWithShootMediaFile($shoot, $file, $user)
        ) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $request->validate([
            'filename' => ['required', 'string', 'max:255'],
        ]);

        $incoming = $this->shootMediaInteractionService->normalizeDisplayFilename(
            (string) $request->input('filename'),
            (string) $file->filename
        );

        try {
            return response()->json($this->shootMediaInteractionService->renameFile($file, $incoming));
        } catch (\Throwable $exception) {
            if (! \App\Support\LockedWrite::isLockContention($exception)) {
                throw $exception;
            }

            return response()->json(['message' => 'The media library is busy. The file was not renamed; retry in a moment.', 'retryable' => true], 503)
                ->header('Retry-After', '2');
        }
    }

    public function batchRenameMedia(Request $request, Shoot $shoot)
    {
        $user = auth()->user();
        if (! $this->shootAuthorizationSupport->hasRole($user, ['admin', 'superadmin', 'editing_manager', 'salesRep', 'editor', 'photographer'])) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $validated = $request->validate([
            'file_ids' => ['required', 'array', 'min:1'],
            'file_ids.*' => ['integer'],
            'mode' => ['required', 'string', 'in:prefix,suffix,replace,sequence,numbering'],
            'value' => ['nullable', 'string', 'max:255'],
            'find' => ['nullable', 'string', 'max:255'],
            'replace' => ['nullable', 'string', 'max:255'],
            'start' => ['nullable', 'integer', 'min:0'],
            'digits' => ['nullable', 'integer', 'min:1', 'max:10'],
            'separator' => ['nullable', 'string', 'max:20'],
            'number_action' => ['nullable', 'string', 'in:remove,move,renumber'],
            'number_position' => ['nullable', 'string', 'in:start,end'],
        ]);

        $fileIds = array_values(array_map('intval', $validated['file_ids']));
        $mode = $validated['mode'];
        $value = (string) ($validated['value'] ?? '');
        $find = (string) ($validated['find'] ?? '');
        $replaceWith = (string) ($validated['replace'] ?? '');
        $start = (int) ($validated['start'] ?? 1);
        $digits = (int) ($validated['digits'] ?? 2);
        $separator = array_key_exists('separator', $validated) && $validated['separator'] !== null
            ? (string) $validated['separator']
            : '-';

        if ($mode === 'replace' && $find === '') {
            throw ValidationException::withMessages([
                'find' => ['Find text is required for replace mode.'],
            ]);
        }

        if (in_array($mode, ['prefix', 'suffix'], true) && $value === '') {
            throw ValidationException::withMessages([
                'value' => ['Value is required for '.$mode.' mode.'],
            ]);
        }

        $filesById = $shoot->files()->whereIn('id', $fileIds)->get()->keyBy('id');

        $updated = [];
        $failed = [];
        $pending = [];

        foreach ($fileIds as $index => $fileId) {
            $file = $filesById->get($fileId);
            if (! $file) {
                $failed[] = ['id' => $fileId, 'error' => 'File not found.'];

                continue;
            }

            if (! $this->shootAuthorizationSupport->canInteractWithShootMediaFile($shoot, $file, $user)) {
                $failed[] = ['id' => $fileId, 'error' => 'Forbidden'];

                continue;
            }

            $original = (string) $file->filename;
            $ext = pathinfo($original, PATHINFO_EXTENSION);
            $stem = pathinfo($original, PATHINFO_FILENAME);

            try {
                $suffixExt = $ext !== '' ? '.'.$ext : '';
                if ($mode === 'prefix') {
                    $newName = $value.$stem.$suffixExt;
                } elseif ($mode === 'suffix') {
                    $newName = $stem.$value.$suffixExt;
                } elseif ($mode === 'replace') {
                    $newName = str_replace($find, $replaceWith, $stem).$suffixExt;
                } elseif ($mode === 'numbering') {
                    $newName = app(\App\Services\Shoots\MediaFilenameNumbering::class)->apply(
                        $stem,
                        $validated['number_action'] ?? 'remove',
                        $validated['number_position'] ?? 'end',
                        $separator,
                        $start + $index,
                        $digits,
                        $value,
                    ).$suffixExt;
                } else { // sequence
                    $base = $value !== '' ? $value : $stem;
                    $number = str_pad((string) ($start + $index), $digits, '0', STR_PAD_LEFT);
                    $newName = $base.$separator.$number.$suffixExt;
                }

                $normalized = $this->shootMediaInteractionService->normalizeDisplayFilename($newName, $original);
                $pending[] = ['file' => $file, 'filename' => $normalized];
            } catch (ValidationException $e) {
                $messages = $e->errors();
                $first = 'Filename is invalid.';
                foreach ($messages as $list) {
                    if (! empty($list[0])) {
                        $first = (string) $list[0];
                        break;
                    }
                }
                $failed[] = ['id' => $fileId, 'error' => $first];
            }
        }

        if ($pending !== []) {
            try {
                $result = $this->shootMediaInteractionService->batchRenameFiles($shoot, $pending);
            } catch (\Throwable $exception) {
                if (! \App\Support\LockedWrite::isLockContention($exception)) {
                    throw $exception;
                }

                return response()->json(['message' => 'The media library is busy. No files were renamed; retry in a moment.', 'retryable' => true], 503)
                    ->header('Retry-After', '2');
            }
            $updated = $result['updated'];
            $failed = array_merge($failed, $result['failed']);
        }

        if ($updated === []) {
            return response()->json([
                'message' => 'Batch rename failed',
                'data' => [
                    'updated' => [],
                    'failed' => $failed,
                ],
            ], 422);
        }

        return response()->json([
            'message' => 'Batch rename completed',
            'data' => [
                'updated' => $updated,
                'failed' => $failed,
            ],
        ]);
    }

    public function reorderMedia(Request $request, Shoot $shoot)
    {
        $this->shootAuthorizationSupport->ensureShootAccess($shoot, $request->user());
        if (! $this->shootAuthorizationSupport->hasRole(auth()->user(), ['admin', 'superadmin', 'editing_manager', 'photographer'])) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $request->validate(['files' => 'required|array', 'files.*.id' => 'required|integer', 'files.*.sort_order' => 'required|integer|min:0']);
        $this->ensureManageableFileIds($shoot, collect($request->input('files'))->pluck('id')->all(), $request->user());
        try {
            $this->reorderShootMediaAction->execute($request, $shoot);

            return response()->json(['message' => 'Media order updated successfully']);
        } catch (\Exception $e) {
            \App\Services\ApiErrorResponder::log($e, 'error');

            return response()->json([
                'message' => 'Failed to update media order',
                'error' => \App\Services\ApiErrorResponder::publicMessage($e),
            ], 500);
        }
    }

    public function deleteMedia(Shoot $shoot, ShootFile $file)
    {
        $this->shootAuthorizationSupport->ensureFileBelongsToShoot($shoot, $file);
        $user = auth()->user();
        if (! app(\App\Services\Shoots\ShootMediaDeletionPolicy::class)->allows($shoot, $file, $user)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        try {
            $filename = $file->filename;
            $fileId = (int) $file->id;
            $payload = $this->deleteShootMediaAction->execute($shoot, $file);
            if ($user) {
                try {
                    app(\App\Services\AuditLogService::class)->record('media.delete', $user, $shoot, [
                        'shoot_file_id' => $fileId,
                        'filename' => $filename,
                        'bulk' => false,
                    ]);
                } catch (\Throwable $exception) {
                    \Illuminate\Support\Facades\Log::error('Media deletion committed but audit recording failed.', [
                        'shoot_id' => $shoot->id,
                        'shoot_file_id' => $fileId,
                        'exception' => $exception::class,
                    ]);
                }
            }

            return response()->json($payload);
        } catch (\Exception $e) {
            \App\Services\ApiErrorResponder::log($e, 'error');

            return response()->json([
                'message' => 'Failed to delete file',
                'error' => \App\Services\ApiErrorResponder::publicMessage($e),
            ], 500);
        }
    }

    public function downloadMedia(Request $request, Shoot $shoot, ShootFile $file)
    {
        $user = auth()->user();
        $this->shootAuthorizationSupport->ensureFileBelongsToShoot($shoot, $file);
        if (! $this->shootAuthorizationSupport->canDownloadShootMediaFile($shoot, $file, $user)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        if ($file->isBlockedFromDelivery()) {
            return $this->blockedFileResponse($file);
        }
        if ($this->shootClientReleaseAccessService->isFileReleaseLocked($shoot, $file, $user)) {
            return $this->shootClientReleaseAccessService->downloadLockedResponse();
        }
        app(\App\Services\Media\MediaDownloadUrl::class)->authorizeStaffHandoff($request, $shoot, $user);

        $downloadOptions = $request->validate([
            'format' => 'nullable|in:original,jpg',
            'page' => 'nullable|integer|min:1|max:25',
        ]);
        if (($downloadOptions['format'] ?? 'original') === 'jpg') {
            return $this->downloadShootMediaAction->downloadFloorplanJpegResponse($file, (int) ($downloadOptions['page'] ?? 1));
        }

        // Offline iGUIDE packages live on the private local disk. Always stream
        // them through this authenticated endpoint; never exchange the request
        // for a public-storage or third-party temporary URL.
        if ($file->isIguideOfflinePackage()) {
            return $this->downloadShootMediaAction->downloadResponse($file, $request);
        }

        if ($this->shootAuthorizationSupport->canVideoEditorReadFinalImage($shoot, $file, $user)) {
            return response()->json(['type' => 'redirect', 'url' => VideoEditorReferenceMediaController::fileUrl($file, $user, true)]);
        }

        $acceptHeader = $request->headers->get('Accept', '');
        if (
            $request->prefers(['application/json', 'application/zip']) !== 'application/zip'
            && str_contains($acceptHeader, 'application/json')
            && ! str_contains($acceptHeader, 'application/octet-stream')
        ) {
            $url = $this->downloadShootMediaAction->execute($file);

            return $url
                ? response()->json(['url' => $url])
                : response()->json(['message' => 'File not available'], 404);
        }

        return $this->downloadShootMediaAction->downloadResponse($file, $request);
    }

    public function previewFile(Shoot $shoot, ShootFile $file)
    {
        $user = auth()->user();
        $this->shootAuthorizationSupport->ensureFileBelongsToShoot($shoot, $file);
        if (! $this->shootAuthorizationSupport->canViewShootMediaFile($shoot, $file, $user)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        if ($file->isBlockedFromDelivery()) {
            return $this->blockedFileResponse($file);
        }

        app(\App\Services\Media\MediaDownloadUrl::class)->authorizeStaffHandoff(request(), $shoot, $user);
        $needsWatermark = $this->shootClientReleaseAccessService->isFileReleaseLocked($shoot, $file, $user);

        if ($this->shootAuthorizationSupport->canVideoEditorReadFinalImage($shoot, $file, $user)) {
            return app(VideoEditorReferenceMediaController::class)->file(request(), $shoot, $file, $user);
        }
        return $this->shootMediaReadService->previewFileResponse($file, $needsWatermark);
    }

    public function bulkDownloadMedia(Request $request, Shoot $shoot)
    {
        $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer',
        ]);

        $files = $shoot->files()->whereIn('id', $request->input('ids'))->get();
        if ($files->contains(fn (ShootFile $file) => ! $this->shootAuthorizationSupport->canDownloadShootMediaFile($shoot, $file, $request->user()))) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        if ($blocked = $files->first(fn (ShootFile $file) => $file->isBlockedFromDelivery())) {
            return $this->blockedFileResponse($blocked);
        }
        if ($files->contains(fn (ShootFile $file) => $this->shootClientReleaseAccessService->isFileReleaseLocked($shoot, $file, $request->user()))) {
            return $this->shootClientReleaseAccessService->downloadLockedResponse();
        }

        $urls = $this->shootMediaReadService->resolveBulkDownloadUrls($shoot, $request->input('ids'));

        return response()->json([
            'count' => count($urls),
            'urls' => $urls,
        ]);
    }

    public function downloadSelectedFiles(Request $request, Shoot $shoot)
    {
        return $this->downloadSelectedShootFilesAction->execute($request, $shoot, $request->user());
    }

    public function bulkDeleteMedia(Request $request, Shoot $shoot)
    {
        $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer',
        ]);

        $files = $shoot->files()->whereIn('id', $request->input('ids'))->get();
        abort_unless($files->count() === count(array_unique($request->input('ids'))), 404, 'File not found');
        $user = auth()->user();
        if (
            ! $this->shootAuthorizationSupport->hasRole($user, ['admin', 'superadmin', 'editing_manager', 'photographer', 'editor'])
            || $files->contains(fn (ShootFile $file) => ! app(\App\Services\Shoots\ShootMediaDeletionPolicy::class)->allows($shoot, $file, $user))
        ) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $result = $this->shootMediaInteractionService->bulkDelete(
            $shoot,
            $files
        );

        return response()->json($result['payload'], $result['status']);
    }

    public function getFiles($id, Request $request)
    {
        $shoot = Shoot::findOrFail($id);
        if (! $this->shootAuthorizationSupport->canAccessShootMedia($shoot, $request->user())) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        app(\App\Services\Media\MediaDownloadUrl::class)->authorizeStaffHandoff($request, $shoot, $request->user());
        return response()->json($this->shootMediaReadService->getFilesPayload($shoot, $request));
    }

    public function listMedia($id, Request $request)
    {
        $shoot = Shoot::findOrFail($id);
        if (! $this->shootAuthorizationSupport->canAccessShootMedia($shoot, $request->user())) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        app(\App\Services\Media\MediaDownloadUrl::class)->authorizeStaffHandoff($request, $shoot, $request->user());
        return response()->json(
            $this->shootMediaReadService->listMediaPayload(
                $shoot,
                (string) $request->query('type', 'raw'),
                $request->user()
            )
        );
    }

    public function downloadMediaZip($id, Request $request)
    {
        $shoot = Shoot::findOrFail($id);

        return $this->downloadShootMediaZipAction->execute($request, $shoot);
    }

    public function uploadExtra($id, Request $request)
    {
        $shoot = Shoot::findOrFail($id);
        $user = $request->user();
        $shootServiceId = $request->filled('shoot_service_id')
            ? (int) $request->input('shoot_service_id')
            : null;

        if (! $this->shootAuthorizationSupport->canUploadShootMedia($shoot, $user, 'raw', $shootServiceId)) {
            return $this->uploadForbiddenResponse();
        }

        // This legacy URL now uses the canonical upload contract so provenance,
        // idempotency, partial results, and serialization stay identical.
        $request->merge([
            'upload_type' => 'raw',
            'media_type' => 'extra',
            'is_extra' => true,
        ]);
        $result = $this->uploadShootFilesAction->execute($request, $shoot, $user);

        return response()->json($result['payload'], $result['status']);
    }

    public function createAlbum(Request $request, Shoot $shoot)
    {
        $user = $request->user();
        if ($user->role === 'photographer' && ! $this->shootAuthorizationSupport->isPhotographerAssignedToShoot($shoot, $user)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        if (! $this->shootAuthorizationSupport->hasRole($user, ['admin', 'superadmin', 'editing_manager', 'photographer'])) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $validated = $request->validate([
            'source' => 'required|in:local',
            'folder_path' => 'nullable|string|max:500',
            'photographer_id' => 'nullable|exists:users,id',
            'shoot_service_id' => 'nullable|integer|exists:shoot_service,id',
        ]);

        if (! empty($validated['shoot_service_id']) && ! $shoot->serviceItems()->whereKey($validated['shoot_service_id'])->exists()) {
            return response()->json(['message' => 'Selected service item does not belong to this shoot'], 422);
        }
        if (
            $user->role === 'photographer'
            && ! empty($validated['shoot_service_id'])
            && ! $this->shootAuthorizationSupport->canPhotographerAccessServiceItem($shoot, (int) $validated['shoot_service_id'], $user)
        ) {
            return response()->json(['message' => 'You can only create albums for assigned service items'], 403);
        }
        if ($user->role === 'photographer' && empty($validated['shoot_service_id']) && (string) $shoot->photographer_id !== (string) $user->id) {
            return response()->json(['message' => 'Select an assigned service item for this album'], 422);
        }

        return response()->json([
            'message' => 'Album created successfully',
            'data' => $this->shootAlbumService->createAlbum($shoot, $user, $validated),
        ], 201);
    }

    public function listAlbums(Request $request, Shoot $shoot)
    {
        if (! $this->shootAuthorizationSupport->canAccessShootMedia($shoot, $request->user())) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        return response()->json([
            'data' => $this->shootAlbumService->listAlbums($shoot, $request->user()),
        ]);
    }

    public function uploadMedia(Request $request, Shoot $shoot)
    {
        $user = $request->user();
        $shootServiceId = $request->filled('shoot_service_id')
            ? (int) $request->input('shoot_service_id')
            : null;
        $uploadType = (string) $request->input('type') === 'edited' ? 'edited' : 'raw';

        if (! $this->shootAuthorizationSupport->canUploadShootMedia($shoot, $user, $uploadType, $shootServiceId)) {
            return $this->uploadForbiddenResponse();
        }

        $result = $this->uploadAlbumMediaAction->execute($request, $shoot, $user);

        return response()->json($result['payload'], $result['status']);
    }

    private function uploadForbiddenResponse()
    {
        return response()->json([
            'error_type' => 'forbidden',
            'message' => 'You do not have permission to upload media for this shoot.',
            'uploaded_files' => [],
            'errors' => [[
                'error_type' => 'forbidden',
                'message' => 'You do not have permission to upload media for this shoot.',
                'retryable' => false,
            ]],
            'success_count' => 0,
            'error_count' => 1,
            'partial_success' => false,
        ], 403);
    }

    public function editorDownloadRaw(Request $request, Shoot $shoot)
    {
        $user = $request->user();
        if (! $this->shootAuthorizationSupport->hasRole($user, ['editor', 'admin', 'superadmin', 'editing_manager'])) {
            return $this->withCors(
                response()->json(['error' => 'You are not authorized to download raw files via this endpoint'], 403),
                $request,
            );
        }
        if (! $this->shootAuthorizationSupport->canAccessShootMedia($shoot, $user)) {
            return $this->withCors(
                response()->json(['error' => 'You are not authorized to access raw files for this shoot'], 403),
                $request,
            );
        }

        return $this->shootEditorDownloadService->downloadRaw($request, $shoot, $user);
    }

    public function generateShareLink(Request $request, Shoot $shoot)
    {
        $user = $request->user();
        if ($user->role !== 'editor') {
            return $this->withCors(
                response()->json(['error' => 'Only editors can generate share links'], 403),
                $request,
            );
        }
        if (! $this->shootAuthorizationSupport->canAccessShootMedia($shoot, $user)) {
            return $this->withCors(
                response()->json(['error' => 'You can only generate share links for shoots assigned to you'], 403),
                $request,
            );
        }

        try {
            $payload = $this->generateShootShareLinkAction->execute($request, $shoot, $user);
            $shareLinkId = $payload['share_link_id'] ?? null;
            if ($shareLinkId) {
                $shareLink = $shoot->shareLinks()
                    ->with('creator:id,name')
                    ->find($shareLinkId);
                if ($shareLink) {
                    $payload['share_link_entry'] = $this->shootShareLinkReadService->formatLink($shareLink);
                }
            }

            $status = (($payload['type'] ?? null) === 'preparing') ? 202 : 200;
            $message = $status === 202
                ? ($payload['message'] ?? 'Preparing your share link.')
                : 'Share link generated successfully';

            return $this->withCors(
                response()->json(array_merge($payload, ['message' => $message]), $status),
                $request,
            );
        } catch (\InvalidArgumentException $e) {
            return $this->withCors(
                response()->json(['error' => \App\Services\ApiErrorResponder::publicMessage($e)], 404),
                $request,
            );
        } catch (\Exception $e) {
            \App\Services\ApiErrorResponder::log($e, 'error');

            return $this->withCors(
                response()->json(['error' => 'Failed to generate share link: '.\App\Services\ApiErrorResponder::publicMessage($e)], 500),
                $request,
            );
        }
    }

    /**
     * Keep files withheld until clean; distinguish pending scans from infection.
     */
    protected function blockedFileResponse(ShootFile $file)
    {
        return response()->json($file->deliveryScanError(), 403);
    }

    protected function withCors(Response $response, Request $request): Response
    {
        $origin = $request->headers->get('Origin', '*');

        $response->headers->set('Access-Control-Allow-Origin', $origin);
        $response->headers->set('Access-Control-Allow-Methods', 'GET, POST, PUT, DELETE, OPTIONS');
        $response->headers->set('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Requested-With');
        $response->headers->set('Access-Control-Allow-Credentials', 'true');

        return $response;
    }

    public function listShareLinks(Request $request, Shoot $shoot)
    {
        if (! $this->shootAuthorizationSupport->canAccessShootMedia($shoot, $request->user())) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        return response()->json([
            'data' => $this->shootShareLinkReadService->listLinks($shoot, $request->user()),
        ]);
    }

    public function revokeShareLink(Request $request, Shoot $shoot, $linkId)
    {
        $user = $request->user();
        if (! $this->shootAuthorizationSupport->canAccessShootMedia($shoot, $user)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        $link = $shoot->shareLinks()->findOrFail($linkId);

        if ($user->role === 'editor' && $link->created_by !== $user->id) {
            return response()->json(['error' => 'You can only revoke your own share links'], 403);
        }
        if ($link->is_revoked) {
            return response()->json(['error' => 'Link is already revoked'], 400);
        }

        return response()->json($this->revokeShootShareLinkAction->execute($shoot, $link, $user));
    }

    public function reorderFiles(Request $request, Shoot $shoot)
    {
        $user = $request->user();
        $this->shootAuthorizationSupport->ensureShootAccess($shoot, $user);
        $request->validate([
            'file_ids' => 'required|array|min:1',
            'file_ids.*' => 'integer',
        ]);

        $customerCuration = $this->shootAuthorizationSupport->isCustomerMediaCurator($user);
        if (! $this->shootAuthorizationSupport->hasRole($user, ['admin', 'superadmin', 'editing_manager', 'photographer', 'editor']) && ! $customerCuration) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        if ($this->shootAuthorizationSupport->isClientUser($user) && (string) $shoot->client_id !== (string) $user->id) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $fileIds = $request->input('file_ids');
        if (! $customerCuration) {
            $this->ensureManageableFileIds($shoot, $fileIds, $user);
        }
        if ($customerCuration) {
            $files = $shoot->files()->whereIn('id', $fileIds)->get();
            $canCurate = $this->shootAuthorizationSupport->canManageCustomerMediaCuration($shoot, $user);
            // A contractor with a secondary rep role retains their assigned production files.
            $contractorAccess = fn (ShootFile $file) => $this->shootAuthorizationSupport->hasRole($user, ['photographer', 'editor'])
                && $this->shootAuthorizationSupport->canInteractWithShootMediaFile($shoot, $file, $user);
            abort_unless($canCurate || $files->contains($contractorAccess), 403);
            $manageableCount = $files->filter(fn (ShootFile $file) => $contractorAccess($file)
                || ($canCurate && ! $file->is_hidden && $this->shootAuthorizationSupport->isCustomerCuratableFile($file)))->count();

            if ($manageableCount !== count(array_unique($fileIds))) {
                return response()->json(['message' => 'Only authorized media from this shoot can be reordered.'], 422);
            }
        }

        return response()->json($this->shootMediaInteractionService->reorderFiles($shoot, $fileIds, $user));
    }

    public function toggleFileHidden(Request $request, Shoot $shoot)
    {
        $user = $request->user();
        $request->validate([
            'file_ids' => 'required|array|min:1',
            'file_ids.*' => 'integer',
            'hidden' => 'required|boolean',
        ]);

        if (! $this->shootAuthorizationSupport->canAccessShootMedia($shoot, $user)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        $customer = $this->shootAuthorizationSupport->isCustomerMediaCurator($user);
        $curation = $this->shootAuthorizationSupport->canManageCustomerMediaCuration($shoot, $user);
        abort_if($customer && ! $curation && ! $this->shootAuthorizationSupport->hasRole($user, ['photographer', 'editor']), 403, 'Forbidden');
        $fileIds = array_values(array_unique($request->input('file_ids', [])));
        $files = $shoot->files()->whereIn('id', $fileIds)->get();
        if ($files->count() !== count($fileIds)
            || $files->contains(fn (ShootFile $file) => ! $this->shootAuthorizationSupport->canManageFileVisibility($shoot, $file, $user, $curation))) {
            return response()->json(['message' => 'Only safe completed media from this shoot can be hidden or restored.'], $customer ? 422 : 403);
        }
        if (! $request->boolean('hidden') && $files->contains(fn (ShootFile $file) => $file->isClientHidden())) {
            return response()->json(['message' => 'Some selected media is hidden from the client. Turn off "Hidden from client" in Mark media to show it again.'], 422);
        }

        return response()->json($this->shootMediaInteractionService->toggleHidden(
            $shoot,
            $request->input('file_ids'),
            $request->boolean('hidden'),
            $user
        ));
    }

    /** Mark media Hidden from the client (or show it again). Staff only. */
    public function setFileClientVisibility(Request $request, Shoot $shoot)
    {
        $user = $request->user();
        if (! $this->shootAuthorizationSupport->canManageClientHiddenMedia($user)) {
            return response()->json(['message' => 'Only admins and editing managers can hide media from the client.'], 403);
        }
        $request->validate([
            'file_ids' => 'required|array|min:1|max:1000',
            'file_ids.*' => 'integer',
            'hidden' => 'required|boolean',
        ]);

        return response()->json($this->shootMediaInteractionService->setClientHidden(
            $shoot,
            $request->input('file_ids'),
            $request->boolean('hidden'),
            $user
        ));
    }

    public function reclassifyFiles(Request $request, Shoot $shoot)
    {
        $user = $request->user();
        $request->validate([
            'file_ids' => 'required|array|min:1',
            'file_ids.*' => 'integer|exists:shoot_files,id',
            'media_type' => 'required|string|in:floorplan,raw,edited,photos,main,main_photos,extra,virtual_staging,green_grass,twilight,drone',
        ]);

        if (
            ! $this->shootAuthorizationSupport->hasRole($user, ['admin', 'superadmin', 'editing_manager', 'photographer', 'editor'])
            || ! $this->shootAuthorizationSupport->canAccessShootMedia($shoot, $user)
        ) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $files = $shoot->files()->whereIn('id', $request->input('file_ids'))->get();
        if ($files->contains(fn (ShootFile $file) => ! $this->shootAuthorizationSupport->canInteractWithShootMediaFile($shoot, $file, $user))) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        return response()->json($this->shootMediaInteractionService->reclassify(
            $shoot,
            $request->input('file_ids'),
            $request->input('media_type')
        ));
    }

    /**
     * Record the bracket size one service on this shoot was captured at.
     *
     * Bracket size is execution state on the shoot-service row, not a shoot-wide
     * setting: the same shoot can be Exterior at 5x by one photographer and Twilight at
     * 3x by another. Until now the picker only held local React state, so a size the
     * user chose was never durable and was lost on reload.
     *
     * Changing the size after raws exist re-cuts that service's stacks, so it cannot be
     * a silent side effect. The client has to opt in with `restack=true`, which is the
     * deliberate "Change & Restack this service" action; without it a request that would
     * disturb existing frames is refused and the caller is told why. Restacking is always
     * scoped to the one service, so another photographer's work is never touched.
     */
    public function updateServiceBracketMode(Request $request, Shoot $shoot, ShootService $shootService)
    {
        $user = $request->user();

        $validated = $request->validate([
            'bracket_mode' => 'present|nullable|integer|in:3,5',
            'restack' => 'sometimes|boolean',
        ]);

        if (
            ! $this->shootAuthorizationSupport->hasRole($user, ['admin', 'superadmin', 'editing_manager', 'photographer'])
            || ! $this->shootAuthorizationSupport->canAccessShootMedia($shoot, $user)
        ) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        // The row must belong to this shoot. Route-model binding resolves it globally,
        // so without this a caller could address another shoot's execution row.
        if ((int) $shootService->shoot_id !== (int) $shoot->id) {
            return response()->json([
                'error_type' => 'invalid_service_item',
                'message' => 'Selected service item does not belong to this shoot.',
            ], 422);
        }

        // A photographer may only set the size for work assigned to them.
        if ($this->shootAuthorizationSupport->hasRole($user, ['photographer'])) {
            $assignedToActor = (string) $shootService->photographer_id === (string) $user->id
                || (! $shootService->photographer_id && (string) $shoot->photographer_id === (string) $user->id);

            if (! $assignedToActor) {
                return response()->json([
                    'error_type' => 'forbidden',
                    'message' => 'You can only change the bracket size for services assigned to you.',
                ], 403);
            }
        }

        $shootService->loadMissing(['service', 'shoot']);
        $brackets = app(BracketModeResolver::class);
        $restackRequested = (bool) ($validated['restack'] ?? false);

        if ($brackets->hasRawFiles($shootService) && ! $restackRequested) {
            return response()->json([
                'error_type' => 'restack_required',
                'message' => 'This service already has raw files. Changing its bracket size has to re-cut those stacks, so confirm "Change & Restack this service".',
                'shoot_service_id' => (int) $shootService->id,
                'bracket_mode' => $shootService->bracket_mode !== null ? (int) $shootService->bracket_mode : null,
                'effective_bracket_mode' => $brackets->effectiveBracketMode($shootService),
                'had_raw_files' => true,
            ], 409);
        }

        try {
            $result = app(ChangeServiceBracketModeAction::class)->execute(
                $shootService,
                $validated['bracket_mode'] !== null ? (int) $validated['bracket_mode'] : null,
                $restackRequested
            );
        } catch (ValidationException $exception) {
            return response()->json([
                'error_type' => 'invalid_bracket_mode',
                'message' => collect($exception->errors())->flatten()->first() ?? 'Bracket size could not be changed.',
                'errors' => $exception->errors(),
            ], 422);
        }

        return response()->json($result);
    }

    private function ensureManageableFileIds(Shoot $shoot, array $fileIds, \App\Models\User $user): void
    {
        $files = $shoot->files()->whereIn('id', $fileIds)->get();
        abort_unless($files->count() === count(array_unique($fileIds)), 404, 'File not found');
        foreach ($files as $file) {
            abort_unless($this->shootAuthorizationSupport->canInteractWithShootMediaFile($shoot, $file, $user), 403, 'Forbidden');
        }
    }

    private function mediaCounts(Shoot $shoot): array
    {
        return [
            'raw_photo_count' => $shoot->raw_photo_count,
            'edited_photo_count' => $shoot->edited_photo_count,
            'extra_photo_count' => $shoot->extra_photo_count,
            // Derived per service item; see BracketModeResolver. The stored column
            // is legacy and was always 0 in practice.
            'expected_raw_count' => app(\App\Services\Shoots\BracketModeResolver::class)->expectedRawForShoot($shoot),
            'expected_final_count' => $shoot->expected_final_count,
            'raw_missing_count' => $shoot->raw_missing_count,
            'edited_missing_count' => $shoot->edited_missing_count,
            // Legacy shoot-wide value; per-service bracket state is on the items.
            'bracket_mode' => $shoot->bracket_mode,
        ];
    }
}
