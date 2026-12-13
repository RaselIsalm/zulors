<?php

use App\Database\Configs\Table;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table(Table::PAYMENTS, function (Blueprint $table) {
            $table->string('request_idempotency_key', 128)->nullable();
            $table->timestamp('stripe_reconciled_at')->nullable();
            $table->unique(['user_id', 'request_idempotency_key'], 'payments_request_idempotency_unique');
        });

        Schema::table(Table::WALLET_TRANSACTIONS, function (Blueprint $table) {
            $table->string('idempotency_key', 160)->nullable()->unique();
        });
        Schema::table(Table::WALLETS, function (Blueprint $table) {
            $table->unsignedBigInteger('payment_hold_cents')->default(0);
            $table->boolean('payment_review_required')->default(false);
        });

        Schema::create('ad_charge_receipts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('ad_id')->index();
            $table->string('receipt_key', 100)->unique();
            $table->uuid('delivery_id')->nullable()->index();
            $table->unsignedBigInteger('source_event_id')->nullable()->index();
            $table->uuid('allocation_id')->nullable()->index();
            $table->string('event_type', 40);
            $table->unsignedInteger('amount_cents');
            $table->char('currency', 3);
            $table->string('billing_policy_version', 40)->nullable();
            $table->string('creative_version', 64)->nullable();
            $table->timestamp('occurred_at');
            $table->timestamp('created_at');
            $table->index(['ad_id', 'occurred_at'], 'ad_charge_receipt_ad_time');
        });

        Schema::create('payment_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 32);
            $table->string('provider_event_id', 128);
            $table->string('event_type', 120);
            $table->string('object_id', 160)->nullable();
            $table->json('payload')->nullable();
            $table->string('status', 24)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
            $table->unique(['provider', 'provider_event_id'], 'payment_webhook_provider_event_unique');
            $table->index(['status', 'updated_at'], 'payment_webhook_recovery_index');
        });

        Schema::create('payment_adjustments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('payment_id')->index();
            $table->string('provider_adjustment_id', 160)->unique();
            $table->string('kind', 32);
            $table->unsignedBigInteger('amount_cents');
            $table->char('currency', 3);
            $table->unsignedBigInteger('wallet_debited_cents')->default(0);
            $table->unsignedBigInteger('wallet_held_cents')->default(0);
            $table->string('status', 24)->default('review');
            $table->json('metadata')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_adjustments');
        Schema::dropIfExists('payment_webhook_events');
        Schema::dropIfExists('ad_charge_receipts');
        Schema::table(Table::WALLET_TRANSACTIONS, function (Blueprint $table) {
            $table->dropUnique(['idempotency_key']);
            $table->dropColumn('idempotency_key');
        });
        Schema::table(Table::WALLETS, function (Blueprint $table) {
            $table->dropColumn('payment_review_required');
            $table->dropColumn('payment_hold_cents');
        });
        Schema::table(Table::PAYMENTS, function (Blueprint $table) {
            $table->dropUnique('payments_request_idempotency_unique');
            $table->dropColumn(['stripe_reconciled_at', 'request_idempotency_key']);
        });
    }
};
