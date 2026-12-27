<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_template_likes', function (Blueprint $table) {
            $table->string('template_id', 24);
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['template_id', 'user_id']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_template_likes');
    }
};
