<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_assets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('client_id')->constrained('users')->cascadeOnDelete();
            $table->string('name');
            $table->string('mime', 50);
            $table->unsignedBigInteger('size');
            $table->char('checksum', 64);
            $table->timestamp('created_at');
            $table->unique(['client_id', 'checksum']);
        });

        Schema::create('social_designs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('client_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('automation_key')->nullable()->unique();
            $table->timestamps();
            $table->index(['client_id', 'updated_at']);
        });
        Schema::create('social_design_versions', function (Blueprint $table) {
            $table->foreignUuid('design_id')->constrained('social_designs')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->json('payload');
            $table->timestamp('created_at');
            $table->primary(['design_id', 'version']);
        });
        Schema::create('social_posts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('client_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('design_id');
            $table->unsignedInteger('version');
            $table->foreign(['design_id', 'version'])->references(['design_id', 'version'])->on('social_design_versions')->cascadeOnDelete();
            $table->uuid('request_key');
            $table->char('request_hash', 64);
            $table->string('channel', 32);
            $table->string('mode', 10);
            $table->uuid('connection_id')->nullable();
            $table->json('payload');
            $table->string('timezone', 80);
            $table->timestamp('scheduled_at');
            $table->timestamp('approved_at');
            $table->timestamp('rights_confirmed_at');
            $table->string('status', 32);
            $table->string('error')->nullable();
            $table->string('receipt_id')->nullable();
            $table->string('provider_request_id', 200)->nullable();
            $table->text('receipt_url')->nullable();
            $table->timestamp('reminder_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('next_check_at')->nullable();
            $table->unsignedSmallInteger('checks')->default(0);
            $table->timestamps();
            $table->unique(['client_id', 'request_key', 'channel']);
            $table->index(['client_id', 'scheduled_at']);
            $table->index(['status', 'scheduled_at']);
            $table->index(['status', 'next_check_at']);
        });
        Schema::create('social_post_events', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('post_id')->constrained('social_posts')->cascadeOnDelete();
            $table->string('status', 32);
            $table->string('reason')->nullable();
            $table->timestamp('created_at');
            $table->index(['post_id', 'id']);
        });
        Schema::create('social_draft_rules', function (Blueprint $table) {
            $table->foreignId('client_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->json('settings');
            $table->timestamp('starts_at');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->index(['enabled', 'last_checked_at']);
        });
    }

    public function down(): void
    {
        foreach (['social_draft_rules', 'social_post_events', 'social_posts', 'social_design_versions', 'social_designs', 'social_assets'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
