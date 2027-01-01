<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('virtual_cards', function (Blueprint $table) {
            $table->uuid('limit_request_id')->nullable();
            $table->unsignedBigInteger('limit_target_cents')->nullable();
        });
        Schema::create('linked_wallet_debits', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('wallet_id');
            $table->uuid('card_id');
            $table->string('request_key', 160)->unique();
            $table->unsignedBigInteger('amount_cents');
            $table->string('operation', 24);
            $table->text('payload')->nullable();
            $table->string('status', 16)->default('pending');
            $table->unsignedBigInteger('confirmed_cents')->nullable();
            $table->timestamps();
            $table->index(['status', 'updated_at']);
            $table->index(['wallet_id', 'status']);
        });
    }

    public function down(): void
    {
        if (DB::table('linked_wallet_debits')->where('status', 'pending')->exists()) {
            throw new LogicException('Reconcile pending linked wallet debits before rollback.');
        }
        Schema::dropIfExists('linked_wallet_debits');
        Schema::table('virtual_cards', fn (Blueprint $table) => $table->dropColumn(['limit_request_id', 'limit_target_cents']));
    }
};
