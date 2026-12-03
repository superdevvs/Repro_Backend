<?php

namespace App\Services\LightboxAi;

use App\Exceptions\EnhancementInputException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\ImageManager;
use RuntimeException;

final class EditFiles
{
    public const THUMBNAIL_EDGE = 256;

    public static function disk(): FilesystemAdapter
    {
        return Storage::disk('studio_media_enhancements');
    }

    public static function path(int $id, string $part): string
    {
        return "lightbox-edit-{$id}-{$part}";
    }

    public static function dimensions(string $bytes): array
    {
        $size = strlen($bytes) > 0 && strlen($bytes) <= 100 * 1024 * 1024 ? @getimagesizefromstring($bytes) : false;
        if (! $size || ! in_array($size[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)
            || $size[0] * $size[1] > 100_000_000) {
            throw new EnhancementInputException('The edit did not return a supported photo.');
        }
        return $size;
    }

    public static function jpeg(string $bytes, ?int $maxEdge = null): string
    {
        $size = self::dimensions($bytes);
        if ($size[2] === IMAGETYPE_JPEG && ($maxEdge === null || max($size[0], $size[1]) <= $maxEdge)) {
            return $bytes;
        }
        $image = ImageManager::gd()->read($bytes)->orient();
        if ($maxEdge) $image->scaleDown(width: $maxEdge, height: $maxEdge);
        return (string) $image->toJpeg(95);
    }

    /** All writers use same-directory rename. A second process only sees complete files. */
    public static function put(string $path, string $bytes): void
    {
        self::dimensions($bytes);
        $disk = self::disk();
        $temp = $path.'.'.bin2hex(random_bytes(6)).'.tmp';
        try {
            if (! $disk->put($temp, $bytes, ['visibility' => 'private']) || ! rename($disk->path($temp), $disk->path($path))) {
                throw new RuntimeException('The private edit could not be saved.');
            }
        } finally {
            $disk->delete($temp);
        }
    }
}
