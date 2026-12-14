<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shoot_3d_plan_archives', function (Blueprint $table) {
            $table->foreignId('shoot_id')->primary()->constrained('shoots')->cascadeOnDelete();
            $table->unsignedBigInteger('shoot_service_id')->nullable();
            $table->string('property_id', 100);
            $table->string('view_id', 100)->nullable();
            $table->string('url', 450);
            $table->char('fingerprint', 64);
            $table->char('revision', 64);
            $table->json('summary');
            $table->char('archive_sha256', 64)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shoot_3d_plan_archives');
    }
};
