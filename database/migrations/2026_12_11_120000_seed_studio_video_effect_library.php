<?php

use App\Models\StudioVideoEffectPreset;
use App\Services\StudioVideo\EffectLibraryDefinitions;
use App\Services\StudioVideo\EffectPresetDefinitions;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        EffectPresetDefinitions::sync();
    }

    public function down(): void
    {
        StudioVideoEffectPreset::query()->whereIn('slug', array_column(EffectLibraryDefinitions::all(), 0))->delete();
    }
};
