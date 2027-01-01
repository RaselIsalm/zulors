<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Combining financial histories requires an explicit ledger reconciliation.
        if (DB::table('wallets')->select('user_id')->groupBy('user_id')->havingRaw('COUNT(*) > 1')->first()) {
            throw new RuntimeException('Resolve duplicate wallet owners before adding the unique index.');
        }

        if (!Schema::hasIndex('wallets', 'wallets_single_owner')) {
            Schema::table('wallets', fn (Blueprint $table) => $table->unique('user_id', 'wallets_single_owner'));
        }
        Schema::create('virtual_card_memberships', function (Blueprint $table) {
            $table->string('provider_mode', 8);
            $table->string('issuer_account', 100);
            $table->unsignedBigInteger('user_id');
            $table->boolean('approved');
            $table->timestamps();
            $table->primary(['provider_mode', 'issuer_account', 'user_id'], 'card_membership_owner');
            $table->index(['provider_mode', 'issuer_account', 'approved'], 'card_membership_approval');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('virtual_card_memberships');
        Schema::table('wallets', fn (Blueprint $table) => $table->dropUnique('wallets_single_owner'));
    }
};
