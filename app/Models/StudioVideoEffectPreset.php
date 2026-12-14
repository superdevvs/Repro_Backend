<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StudioVideoEffectPreset extends Model
{
    protected $guarded = [];

    protected $casts = ['scene_types' => 'array', 'recipe' => 'array', 'enabled' => 'boolean', 'sort_order' => 'integer'];

    public function isRenderOnly(): bool
    {
        return ($this->recipe['renderMode'] ?? null) === 'render';
    }

    /** Effects with their own composition or pinned frames cannot use AI linking. */
    public function blocksLinking(): bool
    {
        return $this->isRenderOnly()
            || ($this->recipe['blocksLinking'] ?? false)
            || ($this->recipe['endFrame'] ?? 'none') !== 'none';
    }

    /** The looks this effect offers, as [{id, name}]; empty when it has only one. */
    public function styles(): array
    {
        return collect($this->recipe['styles'] ?? [])->map(fn (array $style, string $id) => ['id' => $id, 'name' => $style['name'] ?? ucfirst($id)])->values()->all();
    }

    /** The recipe with one look's prompts applied; an unknown or missing look keeps the default. */
    public function recipeFor(?string $style): array
    {
        $recipe = $this->recipe ?? [];
        $picked = $style !== null ? ($recipe['styles'][$style] ?? []) : [];
        unset($recipe['styles'], $picked['name']);

        return $picked + $recipe;
    }

    public function allowsScene(?string $scene): bool
    {
        $types = $this->scene_types ?? ['any'];

        return in_array('any', $types, true) || $scene === null || in_array($scene, $types, true);
    }
}
