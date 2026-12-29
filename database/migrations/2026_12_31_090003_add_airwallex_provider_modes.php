<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('virtual_cards', function (Blueprint $table) {
            $table->string('provider_mode', 4)->default('test');
            $table->boolean('wallet_posting')->default(true);
            $table->dropUnique(['provider_id']);
            $table->unique(['provider_mode', 'provider_id']);
        });

        Schema::table('virtual_card_profiles', function (Blueprint $table) {
            $table->string('provider_mode', 4)->default('test');
            $table->dropUnique(['provider_id']);
            $table->dropUnique(['user_id']);
            $table->unique(['provider_mode', 'provider_id']);
            $table->unique(['provider_mode', 'user_id']);
        });

        Schema::table('virtual_card_transactions', function (Blueprint $table) {
            $table->string('id', 105)->change();
        });
    }

    public function down(): void
    {
        if (DB::table('virtual_cards')->where('provider_mode', 'live')->exists()
            || DB::table('virtual_card_profiles')->where('provider_mode', 'live')->exists()
            || DB::table('virtual_cards')->where('wallet_posting', false)->exists()) {
            throw new RuntimeException('Rolling back would remove card mode or wallet posting history.');
        }
        Schema::table('virtual_cards', function (Blueprint $table) {
            $table->dropUnique(['provider_mode', 'provider_id']);
            $table->unique('provider_id');
            $table->dropColumn(['provider_mode', 'wallet_posting']);
        });
        Schema::table('virtual_card_profiles', function (Blueprint $table) {
            $table->dropUnique(['provider_mode', 'provider_id']);
            $table->dropUnique(['provider_mode', 'user_id']);
            $table->unique('provider_id');
            $table->unique('user_id');
            $table->dropColumn('provider_mode');
        });
        Schema::table('virtual_card_transactions', function (Blueprint $table) {
            $table->string('id', 100)->change();
        });
    }
};
