<?php

namespace App\Services\StudioVideo;

use App\Exceptions\StudioProviderException;
use App\Models\StudioWorkspace;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;

/** Dedicated media root, shared by the Studio worker and PHP-FPM. */
final class ContinuousReelFiles
{
    public const PREFIX = 'reel-';

    public static function exists(string $path): bool
    {
        $root = config('filesystems.disks.studio_reels.root');

        return is_dir($root) && ! is_link($root) && Storage::disk('studio_reels')->exists($path);
    }

    public static function disk(): FilesystemAdapter
    {
        $root = config('filesystems.disks.studio_reels.root');
        // Apply the shared mode before Flysystem creates a root using the
        // current process's umask. Only the worker provisions this directory.
        self::createDirectory($root);

        return Storage::disk('studio_reels');
    }

    public static function ready(): bool
    {
        foreach ([config('filesystems.disks.studio_reels.root'), config('filesystems.disks.studio_receipts.root'),
            storage_path('app/private/studio/reel-work')] as $path) {
            if (empty($path) || is_link($path)) {
                return false;
            }
            while (! file_exists($path)) {
                $parent = dirname($path);
                if ($parent === $path) {
                    return false;
                }
                $path = $parent;
            }
            if (! is_dir($path) || ! is_writable($path)) {
                return false;
            }
        }

        return true;
    }

    /** Check the worker's own filesystem access before uploading photos or placing a paid order. */
    public static function prepare(StudioWorkspace $workspace): void
    {
        $masters = self::disk()->path(self::PREFIX.$workspace->id);
        $receipts = Storage::disk('studio_receipts')->path(hash('sha256', $workspace->id));
        foreach ([$masters, $receipts, storage_path('app/private/studio/reel-work')] as $dir) {
            self::createDirectory($dir);
            clearstatcache(true, $dir);
            if (! is_writable($dir)) {
                throw new StudioProviderException('Studio cannot save the Reel yet. Your draft is saved.');
            }
        }
    }

    private static function createDirectory(string $path): void
    {
        // The parent has setgid and the shared web group. Leave existing
        // directories and all legacy Studio assets untouched.
        $created = ! is_dir($path) && @mkdir($path, 02770, true);
        if (is_link($path) || ! is_dir($path) || ($created && PHP_OS_FAMILY !== 'Windows' && ! @chmod($path, 02770))) {
            throw new StudioProviderException('Private Reel storage is unavailable. Your draft is saved.');
        }
    }
}
