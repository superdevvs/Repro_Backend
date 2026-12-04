<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StudioMusicTrack extends Model
{
    protected $guarded = [];

    protected $hidden = ['path'];

    protected $casts = ['beats' => 'array', 'licence' => 'array', 'enabled' => 'boolean', 'duration_seconds' => 'float', 'bpm' => 'float', 'sort_order' => 'integer'];
}
