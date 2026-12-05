<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\ShootFile;
use App\Models\Shoot;
use App\Services\Shoots\ShootAuthorizationSupport;
use App\Services\Shoots\ShootClientReleaseAccessService;
use App\Services\Shoots\ShootMediaReadService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

class ImageDownloadController extends Controller
{
    /**
     * Download original image file
     */
    public function downloadOriginal(Request $request, $fileId): Response
    {
        $validator = Validator::make(['file_id' => $fileId], [
            'file_id' => 'required|integer|exists:shoot_files,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Invalid file ID',
                'details' => $validator->errors()
            ], 404);
        }

        try {
            $user = Auth::user();
            $shootFile = ShootFile::findOrFail($fileId);
            $shoot = $shootFile->shoot;

            // Authorization check
            if (!$this->canDownloadFile($user, $shoot, $shootFile)) {
                return response()->json([
                    'error' => 'Unauthorized to download this file'
                ], 403);
            }

            // Infected files are blocked from download (Req 15.7).
            if ($shootFile->isBlockedFromDelivery()) {
                return response()->json([
                    'error' => $shootFile->deliveryScanError()['message'],
                    'error_type' => $shootFile->deliveryScanError()['error_type'],
                ], 403);
            }

            if (app(ShootAuthorizationSupport::class)->canVideoEditorReadFinalImage($shoot, $shootFile, $user)) {
                return redirect(VideoEditorReferenceMediaController::fileUrl($shootFile, $user, true));
            }
            app(\App\Services\Media\MediaDownloadUrl::class)->authorizeStaffHandoff($request, $shoot, $user);

            // R2-first: serve the original via a short-lived presigned URL once
            // reads are flipped (raw originals are never exposed via the CDN).
            $media = app(\App\Services\Media\MediaStorage::class);
            if ($media->readFromR2Enabled() || $media->r2Only()) {
                $key = $media->normalizeKey($shootFile->path);
                if ($key && $media->existsOnR2($key)) {
                    Log::info('File download (R2 presigned)', [
                        'file_id' => $fileId,
                        'user_id' => $user->id,
                        'shoot_id' => $shoot->id,
                    ]);

                    return redirect($media->temporaryUrl($key));
                }
            }

            // Check if file exists
            $media = app(\App\Services\Media\MediaStorage::class);
            if (! $media->exists($shootFile->path)) {
                Log::warning("File not found for download", [
                    'file_id' => $fileId,
                    'path' => $shootFile->path
                ]);

                if ($shootFile->dropbox_file_id && $shootFile->dropbox_path) {
                    return $this->downloadFromDropbox($shootFile);
                }

                return response()->json([
                    'error' => 'File not available'
                ], 404);
            }

            $fileName = $shootFile->filename;
            $mimeType = $shootFile->mime_type ?? 'application/octet-stream';

            Log::info("File downloaded", [
                'file_id' => $fileId,
                'filename' => $fileName,
                'user_id' => $user->id,
                'user_role' => $user->role,
                'shoot_id' => $shoot->id
            ]);

            return $media->downloadResponse($shootFile->path, $fileName, [
                'Content-Type' => $mimeType
            ]);

        } catch (\Exception $e) {
            \App\Services\ApiErrorResponder::log($e, 'error');

            return response()->json([
                'error' => 'Failed to download file',
                'message' => config('app.debug') ? \App\Services\ApiErrorResponder::publicMessage($e) : 'Internal server error'
            ], 500);
        }
    }

    /**
     * Download web-sized image (for preview)
     */
    public function downloadWeb(Request $request, $fileId): \Symfony\Component\HttpFoundation\Response
    {
        $validator = Validator::make(['file_id' => $fileId], [
            'file_id' => 'required|integer|exists:shoot_files,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Invalid file ID',
                'details' => $validator->errors()
            ], 404);
        }

        try {
            $user = Auth::user();
            $shootFile = ShootFile::findOrFail($fileId);
            $shoot = $shootFile->shoot;

            // Authorization check
            if (!$this->canViewFile($user, $shoot, $shootFile)) {
                return response()->json([
                    'error' => 'Unauthorized to view this file'
                ], 403);
            }

            // Infected files are blocked from preview (Req 15.7).
            if ($shootFile->isBlockedFromDelivery()) {
                return response()->json([
                    'error' => $shootFile->deliveryScanError()['message'],
                    'error_type' => $shootFile->deliveryScanError()['error_type'],
                ], 403);
            }

            if (app(ShootClientReleaseAccessService::class)->isFileReleaseLocked($shoot, $shootFile, $user)) {
                return app(ShootMediaReadService::class)->previewFileResponse($shootFile, true);
            }

            if (app(ShootAuthorizationSupport::class)->canVideoEditorReadFinalImage($shoot, $shootFile, $user)) {
                return app(VideoEditorReferenceMediaController::class)->file($request, $shoot, $shootFile, $user);
            }
            app(\App\Services\Media\MediaDownloadUrl::class)->authorizeStaffHandoff($request, $shoot, $user);

            // Check if web version exists
            $webPath = $shootFile->web_path;

            // R2-first: web previews are public/delivered assets — redirect to the
            // CDN once reads are flipped.
            $media = app(\App\Services\Media\MediaStorage::class);
            if ($webPath && ($media->readFromR2Enabled() || $media->r2Only())) {
                $key = $media->normalizeKey($webPath);
                if ($key && $media->existsOnR2($key)) {
                    return redirect($media->temporaryUrl($key));
                }
            }

            if (!$webPath || !app(\App\Services\Media\MediaStorage::class)->exists($webPath)) {
                return response()->json([
                    'error' => 'Web version not available'
                ], 404);
            }

            $fileName = pathinfo($shootFile->filename, PATHINFO_FILENAME) . '_web.jpg';
            $mimeType = 'image/jpeg';
            return $media->streamResponse($webPath, $mimeType, [
                'Content-Type' => $mimeType,
                'Cache-Control' => 'private, no-store',
                'Content-Disposition' => HeaderUtils::makeDisposition('inline', $fileName, 'preview.jpg')
            ]);

        } catch (\Exception $e) {
            \App\Services\ApiErrorResponder::log($e, 'error');

            return response()->json([
                'error' => 'Failed to download image',
                'message' => config('app.debug') ? \App\Services\ApiErrorResponder::publicMessage($e) : 'Internal server error'
            ], 500);
        }
    }

    /**
     * Download multiple files as ZIP
     */
    public function downloadMultiple(Request $request): Response
    {
        $validator = Validator::make($request->all(), [
            'file_ids' => 'required|array',
            'file_ids.*' => 'integer|exists:shoot_files,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Invalid file IDs',
                'details' => $validator->errors()
            ], 400);
        }

        try {
            $user = Auth::user();
            $fileIds = $request->input('file_ids');
            // Delivery order so the numbered ZIP entries below come out in the
            // curated sequence rather than primary-key order.
            $files = ShootFile::whereIn('id', $fileIds)->inDeliveryOrder()->get();
            $downloadableFiles = [];
            $media = app(\App\Services\Media\MediaStorage::class);
            $r2Reads = $media->readFromR2Enabled() || $media->r2Only();

            // Check authorization for each file
            foreach ($files as $file) {
                // Infected files are blocked from download (Req 15.7).
                if ($file->isBlockedFromDelivery()) {
                    continue;
                }
                if ($this->canDownloadFile($user, $file->shoot, $file)) {
                    $onR2 = $r2Reads && ($key = $media->normalizeKey($file->path)) && $media->existsOnR2($key);
                    if ($media->exists($file->path) || $onR2) {
                        $downloadableFiles[] = $file;
                    }
                }
            }

            if (empty($downloadableFiles)) {
                return response()->json([
                    'error' => 'No files available for download'
                ], 404);
            }

            // Create ZIP file
            $zipFileName = 'images_' . date('Y-m-d_H-i-s') . '.zip';
            $zipPath = tempnam(sys_get_temp_dir(), 'download_');
            if ($zipPath === false) {
                throw new \RuntimeException('Failed to create temporary ZIP file');
            }

            $zip = new \ZipArchive();
            if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== TRUE) {
                return response()->json([
                    'error' => 'Failed to create ZIP file'
                ], 500);
            }

            // Add files to ZIP, sourcing from local when present and otherwise
            // pulling from R2 into a temp file (cleaned up after the archive is built).
            $tempSources = [];
            // Entry names carry their position because no unzip tool preserves
            // ZIP ordering on extraction. Stored filenames are not modified.
            $formatter = app(\App\Services\Shoots\DeliveryFilenameFormatter::class);
            $total = count($downloadableFiles);
            $position = 1;
            $usedNames = [];

            foreach ($downloadableFiles as $file) {
                $entryName = $formatter->deduplicate(
                    $formatter->archivePathForFile($file, $position, $total, basename((string) $file->path)),
                    $usedNames
                );

                $filePath = $media->absolutePath($file->path);
                if ($filePath && file_exists($filePath)) {
                    app(\App\Services\Media\ArchiveCompressionPolicy::class)->addFile($zip, $filePath, $entryName, (int) $file->shoot_id);
                    $position++;
                    continue;
                }

                if ($r2Reads) {
                    $key = $media->normalizeKey($file->path);
                    $contents = $key ? $media->get($key) : null;
                    if ($contents !== null) {
                        $tmp = tempnam(sys_get_temp_dir(), 'r2zip_');
                        file_put_contents($tmp, $contents);
                        $tempSources[] = $tmp;
                        app(\App\Services\Media\ArchiveCompressionPolicy::class)->addFile($zip, $tmp, $entryName, (int) $file->shoot_id);
                        $position++;
                    }
                }
            }

            if (! $zip->close()) {
                throw new \RuntimeException('Failed to finish ZIP file');
            }

            foreach ($tempSources as $tmp) {
                @unlink($tmp);
            }

            // Log bulk download
            Log::info("Bulk download", [
                'file_count' => count($downloadableFiles),
                'user_id' => $user->id,
                'user_role' => $user->role
            ]);

            // Return ZIP file
            $shootIds = collect($downloadableFiles)->pluck('shoot_id')->unique();
            return $media->temporaryDownload($zipPath, $zipFileName, [
                'Content-Type' => 'application/zip',
                'Cache-Control' => 'private, no-store',
            ], $shootIds->count() === 1 ? (int) $shootIds->first() : null);

        } catch (\Exception $e) {
            \App\Services\ApiErrorResponder::log($e, 'error');

            return response()->json([
                'error' => 'Failed to create download',
                'message' => config('app.debug') ? \App\Services\ApiErrorResponder::publicMessage($e) : 'Internal server error'
            ], 500);
        }
    }

    /**
     * Check if user can download file
     */
    protected function canDownloadFile($user, Shoot $shoot, ShootFile $file): bool
    {
        return app(ShootAuthorizationSupport::class)->canDownloadShootMediaFile($shoot, $file, $user)
            && ! app(ShootClientReleaseAccessService::class)->isFileReleaseLocked($shoot, $file, $user);
    }

    /**
     * Check if user can view file
     */
    protected function canViewFile($user, Shoot $shoot, ShootFile $file): bool
    {
        $authorization = app(ShootAuthorizationSupport::class);

        return $authorization->canViewShootMediaFile($shoot, $file, $user)
            && (! $file->isIguideOfflinePackage() || $authorization->canManageShootOperations($user));
    }

    /**
     * Download file from Dropbox as fallback
     */
    protected function downloadFromDropbox(ShootFile $shootFile): JsonResponse
    {
        try {
            // This would integrate with your Dropbox service
            // For now, return error
            return response()->json([
                'error' => 'File not available locally. Please contact support.'
            ], 404);

        } catch (\Exception $e) {
            \App\Services\ApiErrorResponder::log($e, 'error');

            return response()->json([
                'error' => 'Failed to download file from backup'
            ], 500);
        }
    }
}
