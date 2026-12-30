<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('virtual_cards', function (Blueprint $t) {
            $t->string('issuer_account', 85)->nullable();
            $t->text('billing')->nullable();
            $t->boolean('freeze_requested')->default(false);
        });
        Schema::table('virtual_card_profiles', function (Blueprint $t) {
            $t->dropUnique(['provider_mode', 'user_id']);
            $t->string('issuer_account', 85)->default('');
            $t->unique(['provider_mode', 'user_id', 'issuer_account'], 'card_profile_owner');
        });
        Schema::table('virtual_card_receipts', fn (Blueprint $t) => $t->char('fingerprint', 64)->nullable());
        Schema::table('virtual_card_reservations', fn (Blueprint $t) => $t->char('period', 7)->nullable());
        Schema::table('virtual_card_transactions', function (Blueprint $t) {
            $t->char('period', 7)->nullable();
            $t->index(['card_id', 'period']);
        });
        Schema::create('virtual_card_drafts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->unsignedBigInteger('user_id');
            $t->string('mode', 4);
            $t->unique(['user_id', 'mode']);
            $t->text('payload');
            $t->timestamp('expires_at')->index();
        });
        Schema::create('virtual_card_audit', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->uuid('card_id')->index();
            $t->string('action', 20);
            $t->char('network_hash', 64);
            $t->char('session_hash', 64);
            $t->timestamp('created_at')->index();
        });
        Schema::create('virtual_card_test_postings', function (Blueprint $t) {
            $t->string('reference', 160)->primary();
            $t->unsignedBigInteger('wallet_id')->index();
            $t->bigInteger('delta_cents');
            $t->timestamp('created_at');
        });
    }

    public function down(): void
    {
        if (DB::table('virtual_cards')->whereNotNull('issuer_account')->exists()
            || DB::table('virtual_card_profiles')->where('issuer_account', '!=', '')->exists()) {
            throw new RuntimeException('Preserve company card history. Disable ordering instead.');
        }
        foreach (['drafts', 'audit', 'test_postings'] as $name) {
            Schema::drop('virtual_card_'.$name);
        }
        Schema::table('virtual_card_transactions', function (Blueprint $t) {
            $t->dropIndex(['card_id', 'period']);
            $t->dropColumn('period');
        });
        Schema::table('virtual_card_reservations', fn (Blueprint $t) => $t->dropColumn('period'));
        Schema::table('virtual_card_receipts', fn (Blueprint $t) => $t->dropColumn('fingerprint'));
        Schema::table('virtual_card_profiles', function (Blueprint $t) {
            $t->dropUnique('card_profile_owner');
            $t->dropColumn('issuer_account');
            $t->unique(['provider_mode', 'user_id']);
        });
        Schema::table('virtual_cards', fn (Blueprint $t) => $t->dropColumn(['issuer_account', 'billing', 'freeze_requested']));
    }
};
