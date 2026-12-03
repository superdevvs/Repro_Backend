<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('lightbox_area_selections', function (Blueprint $table) {
            $table->char('token', 64)->primary();
            $table->char('source_key', 64)->unique();
            $table->foreignId('actor_id')->constrained('users')->cascadeOnDelete();
            $table->string('tool', 32);
            $table->string('state', 20);
            $table->string('receipt')->nullable();
            $table->char('account', 64)->nullable();
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->timestamps();
            $table->index(['state', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lightbox_area_selections');
    }
};
