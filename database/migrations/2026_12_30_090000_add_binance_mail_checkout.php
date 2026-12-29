<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('binance_mail_notices', function (Blueprint $table) {
            $table->id();
            $table->char('fingerprint', 64)->unique();
            $table->string('amount', 80);
            $table->unsignedBigInteger('reported_at')->index();
            $table->dateTime('detected_at');
        });

        Schema::table('binance_deposits', function (Blueprint $table) {
            $table->boolean('mail_checkout')->default(false);
            $table->string('binance_reference', 32)->nullable();
            $table->unsignedBigInteger('binance_paid_at')->nullable();
            $table->dateTime('credit_after')->nullable();
            $table->index(['state', 'credit_after']);
        });

        Schema::table('binance_deposit_receipts', function (Blueprint $table) {
            $table->string('kind', 16)->default('bsc_tx');
            $table->foreignId('mail_notice_id')->nullable()->unique()->constrained('binance_mail_notices');
        });
    }

    public function down(): void
    {
        Schema::table('binance_deposit_receipts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('mail_notice_id');
            $table->dropColumn('kind');
        });
        Schema::table('binance_deposits', function (Blueprint $table) {
            $table->dropIndex(['state', 'credit_after']);
            $table->dropColumn(['mail_checkout', 'binance_reference', 'binance_paid_at', 'credit_after']);
        });
        Schema::dropIfExists('binance_mail_notices');
    }
};
