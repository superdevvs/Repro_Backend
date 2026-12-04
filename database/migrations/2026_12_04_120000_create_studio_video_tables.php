<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('studio_video_effect_presets', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 64)->unique();
            $table->string('name', 80);
            $table->string('category', 24)->index();
            $table->string('description', 255);
            $table->json('scene_types');
            $table->json('recipe');
            $table->string('sample_path')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('enabled')->default(true);
            $table->timestamps();
        });

        Schema::create('studio_music_tracks', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 64)->unique();
            $table->string('name', 80);
            $table->string('mood', 40);
            $table->decimal('duration_seconds', 8, 2);
            $table->decimal('bpm', 6, 2)->nullable();
            $table->string('path');
            $table->json('beats')->nullable();
            $table->json('licence');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('enabled')->default(false);
            $table->timestamps();
        });

        Schema::create('studio_avatar_templates', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 64)->unique();
            $table->string('name', 80);
            $table->string('category', 24)->index();
            $table->boolean('recommended')->default(false);
            $table->unsignedSmallInteger('runtime_seconds');
            $table->string('price_key', 64);
            $table->string('aspect', 8)->default('9:16');
            $table->json('manifest');
            $table->string('sample_path')->nullable();
            $table->string('thumbnail_path')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('enabled')->default(false);
            $table->timestamps();
        });

        Schema::create('studio_avatar_profiles', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 24)->default('pending');
            $table->string('reference_path')->nullable();
            $table->json('consent');
            $table->json('provider_refs')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('studio_video_renders', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('workspace_id')->index();
            $table->unsignedTinyInteger('variant')->default(0);
            $table->string('format', 16);
            $table->string('branding', 16);
            $table->string('resolution', 8);
            $table->string('status', 24)->default('queued')->index();
            $table->string('composition_version', 64)->nullable();
            $table->unsignedInteger('provider_cost_cents')->default(0);
            $table->string('output_path')->nullable();
            $table->string('poster_path')->nullable();
            $table->decimal('duration_seconds', 8, 2)->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_video_renders');
        Schema::dropIfExists('studio_avatar_profiles');
        Schema::dropIfExists('studio_avatar_templates');
        Schema::dropIfExists('studio_music_tracks');
        Schema::dropIfExists('studio_video_effect_presets');
    }
};
