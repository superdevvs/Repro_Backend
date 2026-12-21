<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Existing connections belong to a different provider. Leave them unbound.
        Schema::table('social_provider_accounts', function (Blueprint $table) {
            $table->string('post_for_me_id', 200)->nullable();
            $table->boolean('disconnect_pending')->default(false);
            $table->unique(['user_id', 'channel', 'post_for_me_id'], 'social_provider_account_unique');
        });
        // MySQL requires the replacement index before we remove the foreign key's original index.
        Schema::table('social_provider_accounts', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'channel']);
        });
        Schema::table('social_posts', function (Blueprint $table) {
            // Keep an accepted request bound to its destination even after disconnect.
            $table->string('provider_account_id', 200)->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('social_provider_accounts')->whereNotNull('post_for_me_id')->exists()) {
            throw new RuntimeException('Reconcile and disconnect active Post for Me accounts before rolling back.');
        }

        if (DB::table('social_posts')->whereNotNull('provider_account_id')->where('status', 'processing')->exists()) {
            throw new RuntimeException('Reconcile pending provider requests before rolling back.');
        }
        Schema::table('social_posts', function (Blueprint $table) {
            $table->dropColumn('provider_account_id');
        });
        Schema::table('social_provider_accounts', function (Blueprint $table) {
            $table->unique(['user_id', 'channel']);
        });
        Schema::table('social_provider_accounts', function (Blueprint $table) {
            $table->dropUnique('social_provider_account_unique');
            $table->dropColumn(['post_for_me_id', 'disconnect_pending']);
        });
    }
};
