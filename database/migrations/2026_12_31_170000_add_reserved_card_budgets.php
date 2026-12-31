<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // NULL keeps the original Remote Authorization contract on every existing card.
        Schema::table('virtual_cards', function (Blueprint $t) {
            $t->unsignedBigInteger('funded_limit_cents')->nullable();
            $t->timestamp('budget_released_at')->nullable();
        });
        Schema::create('virtual_card_moves', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->unsignedBigInteger('wallet_id')->index();
            $t->uuid('from_card')->nullable()->index();
            $t->uuid('to_card')->nullable()->index();
            $t->unsignedBigInteger('amount_cents');
            $t->unsignedBigInteger('target_cents');
            $t->string('phase', 20)->index();
            $t->uuid('provider_request_id')->unique();
            $t->timestamp('submitted_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        if (DB::table('virtual_cards')->whereNotNull('funded_limit_cents')->exists()) {
            throw new RuntimeException('Preserve funded cards and their wallet reservations.');
        }
        Schema::drop('virtual_card_moves');
        Schema::table('virtual_cards', fn (Blueprint $t) => $t->dropColumn(['funded_limit_cents', 'budget_released_at']));
    }
};
