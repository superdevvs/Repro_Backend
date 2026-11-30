<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MediaEnhancement extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'user_id' => 'integer', 'shoot_id' => 'integer', 'shoot_file_id' => 'integer',
        'source_version' => 'integer', 'uses_free_allowance' => 'boolean', 'provider_state' => 'array',
    ];
}
