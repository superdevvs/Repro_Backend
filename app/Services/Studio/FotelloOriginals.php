<?php

namespace App\Services\Studio;

use App\Exceptions\StudioProviderException;
use App\Models\ShootFile;
use App\Services\Media\MediaStorage;
use App\Services\Shoots\ShootFileAccessService;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Resolve original exposures from server-owned intake data, never the editable gallery name. */
class FotelloOriginals
{
    public function rememberUpload(string $ref, string $name): void
    {
        Storage::disk('studio_receipts')->put($this->uploadPath($ref), $name);
    }

    private function uploadPath(string $ref): string
    {
        return 'intake/'.hash('sha256', $ref).'.name';
    }

    private function uploadName(string $ref): ?string
    {
        $disk = Storage::disk('studio_receipts');
        $path = $this->uploadPath($ref);
        if ($disk->exists($path)) {
            return $disk->get($path);
        }

        // Older named uploads are recoverable. A storage UUID is not an intake name.
        return Str::isUuid(pathinfo($ref, PATHINFO_FILENAME)) ? null : basename($ref);
    }

    private function shootName(ShootFile $file): ?string
    {
        if (isset($file->metadata['intake_filename'])) {
            return $file->metadata['intake_filename'];
        }
        return self::legacyName((string) $file->stored_filename, (string) $file->filename);
    }

    public static function legacyName(string $stored, string $display): ?string
    {
        // Strip only a complete server prefix, including the timestamp or uniqid('', true).
        // A camera filename beginning with RAW_ or TODO_ alone is not a storage key.
        if (preg_match('/^(?:TODO|LOCAL_TODO|COPIED_TODO|RAW|EXTRA|DRONE|FLOORPLAN|VIRTUAL_STAGING|GREEN_GRASS|TWILIGHT)_(?:[a-f0-9]{13}\d[_.]\d{8}|\d{10})_(.+)$/D', $stored, $match)) {
            return $match[1];
        }

        return $stored !== '' && $stored === $display && ! Str::isUuid(pathinfo($stored, PATHINFO_FILENAME)) ? $stored : null;
    }

    /** Resolve all pending names before reserving a listing. Skip already submitted exposures on resume. */
    public function manifest(array $items, array $state, bool $grouped): array
    {
        $originals = $state['fotello-originals'] ?? [];
        $files = ShootFile::whereIn('id', array_column($items, 'fileId'))->get()->keyBy('id');
        foreach ($items as $item) {
            $id = $item['id'];
            $key = ($grouped ? 'hdr-upload-' : 'photo-').hash('sha256', $id);
            if (! empty($state[$key.($grouped ? '-sent' : '-uploaded')]) || (! $grouped && ! empty($state[$key.'-enhance']))) {
                continue;
            }
            if (! empty($item['stackFileIds'])) {
                throw new StudioProviderException('Select the original exposures for files '.implode(', ', $item['stackFileIds']).' in Full Shoot. A local HDR preview cannot be sent.');
            }
            $file = $files->get($item['fileId'] ?? null);
            $ref = $item['mediaRef'] ?? '';
            $label = isset($item['fileId']) ? 'file #'.$item['fileId'] : 'upload '.$id;
            $name = $file ? $this->shootName($file) : ($ref ? $this->uploadName($ref) : null);
            if (! $name || preg_match('/[\/\\\\\x00-\x1f\x7f]/', $name) || ! pathinfo($name, PATHINFO_EXTENSION)) {
                throw new StudioProviderException("The intake filename for {$label} is missing or invalid. Review the original upload before sending.");
            }
            $entry = ['fileId' => $file?->id, 'filename' => $name, 'version' => (int) ($file?->content_version ?? 1),
                'source' => hash('sha256', $file ? ($file->storage_path ?: $file->path) : $ref)];
            if (isset($originals[$id])) {
                if ($originals[$id] !== $entry) {
                    throw new StudioProviderException("Original {$label} changed during editing. Review it before resuming.");
                }
                continue;
            }
            $exists = $file
                ? app(ShootFileAccessService::class)->findLocalFilePath($file) || app(MediaStorage::class)->exists((string) ($file->storage_path ?: $file->path))
                : Storage::disk(config('studio_uploads.disk', 'public'))->exists($ref);
            if (! $exists) {
                throw new StudioProviderException("Original {$label} ({$name}) is missing. Restore it before sending.");
            }
            $originals[$id] = $entry;
        }

        return $originals;
    }
}
