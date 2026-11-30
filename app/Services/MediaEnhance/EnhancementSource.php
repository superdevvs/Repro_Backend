<?php

namespace App\Services\MediaEnhance;

use App\Exceptions\EnhancementInputException;
use App\Models\ShootFile;
use App\Services\Media\MediaStorage;

class EnhancementSource
{
    public function __construct(private MediaStorage $media) {}

    /** Legacy app storage URLs and current object keys both point to our own storage. */
    public static function originalKeys(ShootFile $file): array
    {
        return array_values(array_unique(array_filter(array_map(self::key(...), [$file->storage_path, $file->path, $file->url]))));
    }

    private static function key(?string $path): ?string
    {
        if (! filled($path)) return null;
        if (str_contains($path, '://')) {
            $parts = parse_url($path);
            if (($parts['host'] ?? null) !== parse_url(config('app.url'), PHP_URL_HOST)
                || ! str_starts_with($parts['path'] ?? '', '/storage/')) return null;
            $path = rawurldecode($parts['path']);
        }
        $path = preg_replace('~^/?storage/~', '', $path);
        if (! $path || str_starts_with($path, '//') || str_contains($path, '\\') || str_contains($path, "\0")
            || in_array('..', explode('/', $path), true)) return null;
        return ltrim($path, '/') ?: null;
    }

    /** Keep temporary R2 copies alive only for the operation that reads them. */
    public function read(ShootFile $file, bool $preferWeb, callable $callback): mixed
    {
        $originals = self::originalKeys($file);
        if (! $originals) throw new EnhancementInputException('The original source is unavailable.');
        $keys = $preferWeb ? array_merge([self::key($file->web_path)], $originals) : $originals;
        foreach (array_unique(array_filter($keys)) as $key) {
            $path = $this->media->absolutePath($key);
            $temporary = false;
            if (! $path && ($this->media->readFromR2Enabled() || $this->media->r2Only())) {
                $path = $this->media->downloadToTemp($key);
                $temporary = (bool) $path;
            }
            if (! $path || ! is_file($path)) continue;
            try {
                return $callback($path, $key, in_array($key, $originals, true));
            } finally {
                if ($temporary) @unlink($path);
            }
        }
        throw new EnhancementInputException('The source media is unavailable.');
    }
}

