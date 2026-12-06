<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ShootThreeDPlan extends Model
{
    public const QUEUED = 'queued';
    public const PROCESSING = 'processing';
    public const READY = 'ready';
    public const FAILED = 'failed';
    public const UNSUPPORTED = 'unsupported';

    protected $fillable = [
        'shoot_id', 'source_file_ids', 'fingerprint', 'generation_id', 'status', 'error_code', 'artifact_sha256',
    ];

    protected $casts = ['source_file_ids' => 'array'];
}
