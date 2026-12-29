<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('binance_deposits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->unique()->constrained('payments')->cascadeOnDelete();
            $table->string('coin', 10);
            $table->string('network', 10)->default('BSC');
            $table->string('address', 42);
            $table->string('crypto_amount', 80);
            $table->string('usd_rate', 40);
            $table->string('transaction_hash', 66)->nullable()->index();
            $table->string('state', 20)->default('awaiting_payment')->index();
            $table->timestamp('quote_expires_at');
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->text('review_note')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('binance_deposit_receipts', function (Blueprint $table) {
            $table->id();
            $table->string('network', 10);
            $table->string('transaction_hash', 66);
            // Keep the consumed transaction reserved even if the originating account/payment is deleted.
            $table->unsignedBigInteger('payment_id')->nullable();
            $table->timestamps();
            $table->unique(['network', 'transaction_hash'], 'binance_receipt_transaction_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('binance_deposit_receipts');
        Schema::dropIfExists('binance_deposits');
    }
};
