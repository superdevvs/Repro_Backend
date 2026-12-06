<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shoot_three_d_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shoot_id')->unique()->constrained()->cascadeOnDelete();
            $table->json('source_file_ids');
            $table->char('fingerprint', 64);
            $table->uuid('generation_id');
            $table->string('status', 24);
            $table->string('error_code', 64)->nullable();
            $table->char('artifact_sha256', 64)->nullable();
            $table->timestamps();
            $table->index(['status', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shoot_three_d_plans');
    }
};
