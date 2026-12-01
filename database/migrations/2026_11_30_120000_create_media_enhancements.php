<?php

use App\Support\MigrationForeignId;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('media_enhancements', function (Blueprint $table) {
            $table->id();
            MigrationForeignId::matching($table, 'user_id', 'users')->constrained('users')->cascadeOnDelete();
            // Retain consumed allowances when a source file or shoot is removed.
            $table->unsignedBigInteger('shoot_id');
            $table->unsignedBigInteger('shoot_file_id');
            $table->unsignedInteger('source_version');
            $table->string('kind', 10);
            $table->string('status', 16)->default('pending');
            $table->boolean('uses_free_allowance');
            $table->string('destination', 12)->nullable();
            $table->json('provider_state')->nullable();
            $table->string('preview_path')->nullable();
            $table->string('final_path')->nullable();
            $table->uuid('version_id')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'kind', 'uses_free_allowance', 'status'], 'media_enhance_quota');
            $table->index(['user_id', 'shoot_id', 'shoot_file_id', 'source_version'], 'media_enhance_source');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_enhancements');
    }
};
