<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('lightbox_ai_scenes', function (Blueprint $table) {
            $table->string('cache_key', 64)->primary();
            $table->string('status', 16);
            $table->json('result')->nullable();
            $table->timestamps();
            $table->index('updated_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lightbox_ai_scenes');
    }
};
