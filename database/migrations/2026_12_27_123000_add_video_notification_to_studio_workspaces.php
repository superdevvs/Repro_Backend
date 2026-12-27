<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studio_workspaces', function (Blueprint $table): void {
            $table->json('video_notification')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('studio_workspaces', function (Blueprint $table): void {
            $table->dropColumn('video_notification');
        });
    }
};
