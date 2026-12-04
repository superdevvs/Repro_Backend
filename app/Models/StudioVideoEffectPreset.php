<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StudioVideoEffectPreset extends Model
{
    protected $guarded = [];

    protected $casts = ['scene_types' => 'array', 'recipe' => 'array', 'enabled' => 'boolean', 'sort_order' => 'integer'];

    /** Effects that already pin the clip's last frame cannot also end on the next photo. */
    public function blocksLinking(): bool
    {
        return ($this->recipe['endFrame'] ?? 'none') !== 'none';
    }

    public function allowsScene(?string $scene): bool
    {
        $types = $this->scene_types ?? ['any'];

        return in_array('any', $types, true) || $scene === null || in_array($scene, $types, true);
    }
}
