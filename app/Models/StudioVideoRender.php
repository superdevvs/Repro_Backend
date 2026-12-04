<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class StudioVideoRender extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $hidden = ['output_path', 'poster_path'];

    protected $casts = ['variant' => 'integer', 'provider_cost_cents' => 'integer', 'duration_seconds' => 'float'];
}
