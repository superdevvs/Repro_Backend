<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class MediaEnhancement extends Model
{
    private const SHARED_RESULT_PREFIX = 'shared-';

    protected $guarded = ['id'];

    protected $casts = [
        'user_id' => 'integer', 'shoot_id' => 'integer', 'shoot_file_id' => 'integer',
        'source_version' => 'integer', 'uses_free_allowance' => 'boolean', 'provider_state' => 'array',
    ];

    public function newResultPath(): string
    {
        // Keep new files directly in the provisioned setgid directory, regardless of the writer's umask.
        return self::SHARED_RESULT_PREFIX.$this->id.'-'.Str::uuid().($this->kind === 'video' ? '.mp4' : '.jpg');
    }

    public static function resultDisk(string $path): FilesystemAdapter
    {
        // Historical preview and final paths start with their numeric enhancement directory.
        return Storage::disk(str_starts_with($path, self::SHARED_RESULT_PREFIX) ? 'studio_media_enhancements' : 'media_enhancements');
    }
}
