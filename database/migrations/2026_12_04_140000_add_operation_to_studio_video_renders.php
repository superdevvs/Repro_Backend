<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studio_video_renders', function (Blueprint $table) {
            $table->string('operation_id', 64)->nullable()->index();
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('studio_video_renders', function (Blueprint $table) {
            $table->dropIndex(['operation_id']);
            $table->dropColumn(['operation_id', 'width', 'height']);
        });
    }
};
