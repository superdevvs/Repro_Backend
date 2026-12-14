<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class ShootThreeDPlanArchive extends Model
{
    protected $table = 'shoot_3d_plan_archives';

    protected $primaryKey = 'shoot_id';

    public $incrementing = false;

    protected $fillable = [
        'shoot_id', 'shoot_service_id', 'property_id', 'view_id', 'url', 'fingerprint',
        'revision', 'summary', 'archive_sha256',
    ];

    protected $casts = [
        'shoot_id' => 'integer',
        'shoot_service_id' => 'integer',
        'summary' => 'array',
    ];
}
