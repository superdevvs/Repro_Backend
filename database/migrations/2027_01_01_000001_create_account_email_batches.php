<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_email_batches', function (Blueprint $table) {
            $table->uuid('request_id')->primary();
            $table->unsignedBigInteger('sender_id');
            $table->char('request_hash', 64);
            $table->unsignedInteger('scheduled');
            $table->timestamp('scheduled_at');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_email_batches');
    }
};
