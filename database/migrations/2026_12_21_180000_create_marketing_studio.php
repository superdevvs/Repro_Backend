<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketing_projects', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('client_id')->constrained('users')->cascadeOnDelete();
            $table->string('format', 20)->nullable();
            $table->unsignedInteger('version')->default(0);
            // One current confirmation per project. A new review revokes the previous one.
            $table->uuid('quote_id')->nullable();
            $table->char('quote_hash', 64)->nullable();
            $table->timestamp('quote_expires_at')->nullable();
            $table->timestamps();
            $table->index(['client_id', 'updated_at']);
        });

        Schema::create('marketing_project_versions', function (Blueprint $table) {
            $table->foreignUuid('project_id')->constrained('marketing_projects')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('title', 180);
            $table->string('mode', 8);
            $table->unsignedInteger('social_version')->nullable();
            $table->json('document');
            $table->uuid('receipt_id')->primary();
            $table->uuid('quote_id')->unique();
            $table->uuid('idempotency_key');
            $table->char('request_hash', 64);
            $table->unsignedBigInteger('amount_cents');
            $table->unsignedBigInteger('remaining_cents');
            $table->timestamp('created_at');
            $table->unique(['project_id', 'version']);
            $table->unique(['project_id', 'idempotency_key'], 'marketing_save_retry');
        });

        Schema::create('marketing_design_edits', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('project_id')->constrained('marketing_projects')->cascadeOnDelete();
            $table->unsignedInteger('base_version');
            $table->uuid('request_id');
            $table->char('request_hash', 64);
            $table->string('status', 16);
            $table->json('plan')->nullable();
            $table->string('provider_response_id', 150)->nullable()->unique();
            $table->string('model', 100)->nullable();
            $table->string('rate_version', 64)->nullable();
            $table->json('meter')->nullable();
            $table->unsignedBigInteger('direct_nanos')->nullable();
            $table->uuid('receipt_id')->nullable()->index();
            $table->timestamps();
            $table->unique(['project_id', 'request_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketing_design_edits');
        Schema::dropIfExists('marketing_project_versions');
        Schema::dropIfExists('marketing_projects');
    }
};
