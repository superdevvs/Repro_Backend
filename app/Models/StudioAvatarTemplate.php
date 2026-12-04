<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StudioAvatarTemplate extends Model
{
    public const CATEGORIES = ['education', 'listings', 'personal-brand'];

    protected $guarded = [];

    protected $casts = ['manifest' => 'array', 'recommended' => 'boolean', 'enabled' => 'boolean', 'runtime_seconds' => 'integer', 'sort_order' => 'integer'];
}
