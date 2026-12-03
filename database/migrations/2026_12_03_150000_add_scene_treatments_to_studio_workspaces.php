<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studio_workspaces', fn (Blueprint $table) => $table->json('scene_treatments')->nullable());
    }

    public function down(): void
    {
        Schema::table('studio_workspaces', fn (Blueprint $table) => $table->dropColumn('scene_treatments'));
    }
};
