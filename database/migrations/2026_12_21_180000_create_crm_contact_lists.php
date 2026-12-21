<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('crm_contact_lists')) {
            Schema::create('crm_contact_lists', function (Blueprint $table) {
                $table->id();
                $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
                $table->string('name', 100);
                $table->string('normalized_name', 150);
                $table->timestamps();
                $table->unique(['owner_id', 'normalized_name']);
            });
        }
        if (! Schema::hasTable('crm_list_members')) {
            Schema::create('crm_list_members', function (Blueprint $table) {
                $table->foreignId('list_id')->constrained('crm_contact_lists')->cascadeOnDelete();
                $table->foreignId('contact_id')->constrained('crm_contacts')->cascadeOnDelete();
                $table->primary(['list_id', 'contact_id']);
                $table->index('contact_id');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_list_members');
        Schema::dropIfExists('crm_contact_lists');
    }
};
