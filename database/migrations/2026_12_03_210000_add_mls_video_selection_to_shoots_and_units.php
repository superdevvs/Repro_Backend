<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['shoots', 'shoot_units'] as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->json('mls_video_selection')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['shoots', 'shoot_units'] as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->dropColumn('mls_video_selection');
            });
        }
    }
};
