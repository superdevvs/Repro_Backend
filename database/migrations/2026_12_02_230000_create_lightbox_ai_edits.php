<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lightbox_ai_edits', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('actor_id');
            $table->unsignedBigInteger('quota_owner_id');
            $table->unsignedBigInteger('shoot_id');
            $table->unsignedBigInteger('shoot_file_id');
            $table->unsignedBigInteger('parent_id')->nullable()->index();
            $table->string('source_kind', 16);
            $table->unsignedInteger('source_version');
            $table->char('source_signature', 64);
            $table->json('source_ids');
            $table->string('tool', 40);
            $table->json('options');
            $table->json('lineage');
            $table->string('recipe_version', 64);
            $table->char('identity_key', 64)->index();
            $table->string('quota_bucket', 64);
            $table->string('quota_state', 16)->default('reserved');
            $table->string('status', 24)->default('queued');
            $table->string('phase')->nullable();
            $table->json('provider_state')->nullable();
            $table->text('preview_path')->nullable();
            $table->text('result_path')->nullable();
            $table->string('preview_mime', 64)->default('image/jpeg');
            $table->string('result_mime', 64)->default('image/jpeg');
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->uuid('version_id')->nullable();
            $table->uuid('undo_version_id')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('undone_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamp('private_bytes_deleted_at')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
            $table->index(['actor_id', 'shoot_id', 'shoot_file_id'], 'lightbox_ai_owner_source');
            $table->index(['quota_owner_id', 'quota_bucket', 'quota_state', 'tool'], 'lightbox_ai_quota');
            $table->index(['status', 'updated_at'], 'lightbox_ai_maintenance');
        });

        Schema::create('lightbox_ai_edit_requests', function (Blueprint $table) {
            $table->unsignedBigInteger('actor_id');
            $table->uuid('request_key');
            $table->char('fingerprint', 64);
            $table->unsignedBigInteger('edit_id');
            $table->primary(['actor_id', 'request_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lightbox_ai_edit_requests');
        Schema::dropIfExists('lightbox_ai_edits');
    }
};
