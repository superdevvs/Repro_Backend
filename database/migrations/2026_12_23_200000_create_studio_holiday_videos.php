<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('studio_holiday_videos', function (Blueprint $table) {
            $table->id();
            $table->string('source_type', 8);
            $table->string('source_id', 36);
            $table->unique(['source_type', 'source_id']);
            $table->char('source_fingerprint', 64);
            $table->string('status', 16)->default('queued');
            $table->timestamp('submission_started_at')->nullable();
            $table->char('provider_account', 64)->nullable();
            $table->string('provider_request_id')->nullable();
            $table->char('input_sha256', 64)->nullable();
            $table->char('output_sha256', 64)->nullable();
            $table->string('error_code', 48)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_holiday_videos');
    }
};
