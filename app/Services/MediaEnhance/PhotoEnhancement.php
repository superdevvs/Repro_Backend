<?php

namespace App\Services\MediaEnhance;

use App\Exceptions\EnhancementInputException;
use App\Models\ShootFile;
use App\Services\AutoenhanceService;
use App\Services\RawThumbnailService;
use App\Services\Shoots\ShootAuthorizationSupport;
use App\Services\Studio\HdrExposureFusion;
use Illuminate\Support\Collection;
use RuntimeException;

class PhotoEnhancement
{
    public function __construct(
        private AutoenhanceService $autoenhance,
        private EnhancementSource $source,
        private RawThumbnailService $raw,
        private HdrExposureFusion $fusion,
        private ShootAuthorizationSupport $media,
    ) {}

    public function submit(ShootFile $file, Collection $members, bool $preview, callable $beforeSubmission): array
    {
        if (! $this->autoenhance->isConfigured()) throw new EnhancementInputException('Photo enhancement is awaiting provider setup.');
        if ($members->count() === 1) {
            return $this->withSource($file, $preview, false,
                fn ($path, $name, $mime, $original) => $this->upload($path, $name, $mime, $original, $beforeSubmission));
        }

        // Read/decode one original at a time. Never mix a web derivative or a thumbnail into an HDR stack.
        $exposures = $members->lazy()->map(fn (ShootFile $member) => $this->readFullExposure($member));
        $merged = $this->fusion->merge($exposures, maxEdge: null);
        $temporary = tempnam(sys_get_temp_dir(), 'enhance-hdr-');
        if ($temporary === false) throw new RuntimeException('Could not prepare the merged photo.');
        try {
            if (file_put_contents($temporary, $merged) !== strlen($merged) || (@getimagesize($temporary)[2] ?? null) !== IMAGETYPE_JPEG) {
                throw new RuntimeException('Could not prepare a valid merged JPEG.');
            }
            unset($merged);
            $name = pathinfo($file->filename, PATHINFO_FILENAME).'-HDR.jpg';
            return $this->upload($temporary, $name, 'image/jpeg', true, $beforeSubmission);
        } finally {
            @unlink($temporary);
        }
    }

    public function readFullExposure(ShootFile $file): string
    {
        return $this->withSource($file, false, true, function (string $path): string {
            $bytes = file_get_contents($path);
            if ($bytes === false || ! @getimagesizefromstring($bytes)) {
                throw new EnhancementInputException('An exposure in this stack could not be decoded.');
            }
            return $bytes;
        });
    }

    private function withSource(ShootFile $file, bool $preferWeb, bool $decodeRaw, callable $callback): mixed
    {
        return $this->source->read($file, $preferWeb, function (string $path, string $key, bool $original) use ($file, $decodeRaw, $callback) {
            $name = $original ? $file->filename : basename($key);
            $mime = $original ? ($file->mime_type ?: $file->file_type) : 'image/jpeg';
            $replacement = null;
            try {
                $cameraRaw = $original && $this->media->isRawCameraFile($file);
                $needsJpegForFusion = $decodeRaw && ($cameraRaw || in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)),
                    ['tif', 'tiff', 'heif', 'heic'], true));
                if ($needsJpegForFusion || ($cameraRaw && $this->raw->autoenhanceNeedsJpegSubstitution($path))) {
                    $replacement = $this->raw->extractFullSizeJpeg($path);
                    if (! $replacement) throw new EnhancementInputException('The full-size RAW source could not be decoded.');
                    $name = pathinfo($name, PATHINFO_FILENAME).'.jpg';
                    $mime = 'image/jpeg';
                }
                return $callback($replacement ?: $path, $name, $mime, $original);
            } finally {
                if ($replacement && is_file($replacement)) @unlink($replacement);
            }
        });
    }

    private function upload(string $path, string $name, ?string $mime, bool $original, callable $beforeSubmission): array
    {
        $beforeSubmission();
        $result = $this->autoenhance->submitEnhancementFile($path, $name, $mime);
        if (isset($result['status']) && is_int($result['status']) && $result['status'] >= 400 && $result['status'] < 500
            && ! in_array($result['status'], [408, 409], true)) {
            throw new EnhancementInputException('The provider rejected this photo. Check its format and the provider account before retrying.');
        }
        if (empty($result['image_id'])) throw new RuntimeException('The photo provider did not confirm the upload.');
        return ['id' => $result['image_id'], 'original' => $original];
    }

    public function status(string $id): string
    {
        $status = $this->autoenhance->getJobStatus($id);
        if (! $status) throw new RuntimeException('Photo processing status is unavailable.');
        return $status['status'];
    }

    public function jpeg(string $id, bool $preview): string
    {
        return $this->autoenhance->downloadEnhancementJpeg($id, $preview);
    }
}
