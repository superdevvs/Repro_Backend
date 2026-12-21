<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('listing_studio_offer_dismissals', function (Blueprint $table) {
            $table->foreignId('client_id')->constrained('users')->cascadeOnDelete();
            $table->string('campaign', 48);
            $table->unsignedTinyInteger('dismissals');
            $table->timestamp('last_dismissed_at');
            $table->primary(['client_id', 'campaign']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('listing_studio_offer_dismissals');
    }
};
