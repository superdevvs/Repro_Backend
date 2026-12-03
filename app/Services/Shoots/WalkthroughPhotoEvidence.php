<?php

namespace App\Services\Shoots;

use App\Models\Shoot;
use App\Models\ShootFile;
use App\Models\User;
use App\Services\Media\MediaStorage;
use App\Support\LockedWrite;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Eloquent\Collection;

class WalkthroughPhotoEvidence
{
    private const MAX_PREVIEW_BYTES = 3 * 1024 * 1024;

    public function __construct(
        private ShootClientReleaseAccessService $releaseAccess,
        private MediaStorage $media,
        private WalkthroughPhotoClassifier $classifier,
    ) {}

    public function version(): string
    {
        return $this->classifier->cacheVersion();
    }

    public function paths(Shoot $shoot, ShootFile $file, User $actor): array
    {
        $paths = $this->releaseAccess->isFileReleaseLocked($shoot, $file, $actor)
            ? [$file->watermarked_thumbnail_path, $file->watermarked_web_path]
            : [$file->thumbnail_path, $file->grid_path, $file->web_path];

        // Only application-managed previews from this shoot may go to the vision provider.
        $keys = array_map(fn ($path) => $this->media->normalizeKey($path), $paths);

        return array_values(array_unique(array_filter($keys, fn ($key) => $key
            && str_starts_with($key, "shoots/{$shoot->id}/")
            && ! str_contains($key, '\\') && ! preg_match('~(?:^|/)\.\.?(?:/|$)~', $key))));
    }

    /**
     * @param Collection<int, ShootFile> $files
     * @param callable(array): void $authorizeBatch
     */
    public function analyze(Shoot $shoot, User $actor, Collection $files, Repository $cache, callable $authorizeBatch): array
    {
        $labels = [];
        foreach ($files->chunk(WalkthroughPhotoClassifier::MAX_BATCH_SIZE) as $batch) {
            $candidates = [];
            foreach ($batch as $file) {
                $paths = $this->paths($shoot, $file, $actor);
                if ($paths !== []) {
                    $candidates[$file->id] = [$file->content_version, $file->getRawOriginal('processed_at'), $paths];
                }
            }
            if ($candidates === []) {
                continue;
            }

            // Room matches use the neighboring thumbnails visible in the request.
            // Reuse a complete unchanged batch, including those relationships.
            $key = 'walkthrough-photo-labels:'.hash('sha256', json_encode([
                $this->version(), $shoot->id, $candidates,
            ], JSON_THROW_ON_ERROR));
            $cached = $cache->get($key);
            if (is_array($cached)) {
                $labels += $cached;
                continue;
            }

            $images = [];
            foreach ($candidates as $id => [, , $paths]) {
                if (($bytes = $this->readPreview($paths)) !== null) {
                    $images[$id] = $bytes;
                }
            }
            if ($images === []) {
                continue;
            }

            $authorizeBatch(array_intersect_key($candidates, $images));
            $classified = $this->classifier->classify($images);
            $labels += $classified;
            if (count($classified) === count($candidates)) {
                LockedWrite::run(fn () => $cache->put($key, $classified, now()->addDays(30)), 'walkthrough-order.evidence');
            }
        }

        return $labels;
    }

    private function readPreview(array $paths): ?string
    {
        foreach ($paths as $path) {
            $size = $this->media->readFromR2Enabled() || $this->media->r2Only()
                ? $this->media->remoteSize($path) ?? $this->media->localSize($path)
                : $this->media->localSize($path);
            if ($size === null || $size < 1 || $size > self::MAX_PREVIEW_BYTES) {
                continue;
            }
            $bytes = $this->media->get($path);
            if ($bytes !== null && $bytes !== '' && strlen($bytes) <= self::MAX_PREVIEW_BYTES) {
                return $bytes;
            }
        }

        return null;
    }
}
