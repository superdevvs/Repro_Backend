<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('lightbox_area_selections', fn (Blueprint $table) => $table->json('items')->nullable());
    }

    public function down(): void
    {
        Schema::table('lightbox_area_selections', fn (Blueprint $table) => $table->dropColumn('items'));
    }
};
