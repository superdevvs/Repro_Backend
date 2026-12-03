<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lightbox_generation_grants', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('actor_id');
            $table->unsignedBigInteger('account_id')->index();
            $table->uuid('request_key');
            $table->unsignedInteger('amount');
            $table->timestamp('created_at');
            $table->unique(['actor_id', 'request_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lightbox_generation_grants');
    }
};
