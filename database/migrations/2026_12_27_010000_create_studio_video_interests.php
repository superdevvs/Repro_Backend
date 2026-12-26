<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('studio_video_interests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('campaign', 40);
            $table->string('source', 24);
            $table->char('email_fingerprint', 64);
            $table->timestamp('consented_at');
            $table->string('email_status', 16)->default('pending');
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedBigInteger('message_id')->nullable();
            $table->timestamps();
            $table->unique(['campaign', 'user_id']);
            $table->index(['campaign', 'consented_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_video_interests');
    }
};
