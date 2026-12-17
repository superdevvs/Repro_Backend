<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('checkin_campaigns', function (Blueprint $t) {
            $t->id();
            $t->json('settings');
            $t->unsignedInteger('version');
        });
        Schema::create('checkin_preferences', function (Blueprint $t) {
            $t->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $t->boolean('enabled')->default(true);
        });
        Schema::create('client_checkins', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('shoot_id')->nullable();
            $t->string('topic', 32);
            $t->date('week');
            $t->integer('cycle');
            $t->json('question');
            $t->timestamp('offered_at')->index();
            $t->timestamp('answered_at')->nullable()->index();
            $t->string('state')->default('shown');
            $t->text('answer')->nullable();
            $t->text('comment')->nullable();
            $t->boolean('flagged')->default(false);
            $t->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('resolved_at')->nullable();
            $t->unique(['user_id', 'week']);
            $t->index(['user_id', 'offered_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_checkins');
        Schema::dropIfExists('checkin_preferences');
        Schema::dropIfExists('checkin_campaigns');
    }
};
