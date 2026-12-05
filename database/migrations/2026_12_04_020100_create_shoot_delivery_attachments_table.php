<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shoot_delivery_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shoot_id')->constrained()->cascadeOnDelete();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('released_by')->nullable()->constrained('users')->nullOnDelete();
            $table->uuid('idempotency_key');
            $table->string('kind', 32);
            $table->string('filename');
            $table->string('path');
            $table->unsignedBigInteger('file_size');
            $table->string('sha256', 64);
            $table->timestamp('released_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['shoot_id', 'idempotency_key'], 'shoot_delivery_attachment_upload_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shoot_delivery_attachments');
    }
};
