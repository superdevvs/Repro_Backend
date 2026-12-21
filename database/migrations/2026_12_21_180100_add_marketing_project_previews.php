<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketing_projects', function (Blueprint $table) {
            // An owner-scoped source identifier, never an expiring or publicly readable URL.
            $table->string('preview_asset_id', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('marketing_projects', function (Blueprint $table) {
            $table->dropColumn('preview_asset_id');
        });
    }
};
