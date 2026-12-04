<?php

use App\Services\StudioVideo\EffectPresetDefinitions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        EffectPresetDefinitions::sync();
    }

    public function down(): void
    {
        DB::table('studio_video_effect_presets')->delete();
    }
};
