<?php

namespace App\Services\MediaEnhance;

use App\Exceptions\EnhancementInputException;
use App\Models\ShootFile;
use App\Services\AutoenhanceService;
use App\Services\RawThumbnailService;
use RuntimeException;

class PhotoEnhancement
{
    public function __construct(private AutoenhanceService $autoenhance, private EnhancementSource $source, private RawThumbnailService $raw) {}

    public function submit(ShootFile $file, bool $preview, callable $beforeSubmission): array
    {
        return $this->source->read($file, $preview, function (string $path, string $key, bool $original) use ($file, $beforeSubmission) {
            $name = $original ? $file->filename : basename($key);
            $mime = $original ? ($file->mime_type ?: $file->file_type) : 'image/jpeg';
            $replacement = null;
            try {
                if ($original && $this->raw->isRawFile($name) && $this->raw->autoenhanceNeedsJpegSubstitution($path)) {
                    $replacement = $this->raw->extractFullSizeJpeg($path);
                    if (! $replacement) throw new EnhancementInputException('The full-size RAW source could not be decoded.');
                    $name = pathinfo($name, PATHINFO_FILENAME).'.jpg';
                    $mime = 'image/jpeg';
                }
                if (! $this->autoenhance->isConfigured()) throw new EnhancementInputException('Photo enhancement is awaiting provider setup.');
                $beforeSubmission();
                $result = $this->autoenhance->submitEnhancementFile($replacement ?: $path, $name, $mime);
                if (isset($result['status']) && is_int($result['status']) && $result['status'] >= 400 && $result['status'] < 500
                    && ! in_array($result['status'], [408, 409], true)) {
                    throw new EnhancementInputException('The provider rejected this photo. Check its format and the provider account before retrying.');
                }
                if (empty($result['image_id'])) throw new RuntimeException('The photo provider did not confirm the upload.');
                return ['id' => $result['image_id'], 'original' => $original];
            } finally {
                if ($replacement && is_file($replacement)) @unlink($replacement);
            }
        });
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

