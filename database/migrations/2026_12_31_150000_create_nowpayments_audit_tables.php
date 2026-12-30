<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('nowpayment_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained('payments');
            $table->string('mode', 10);
            $table->string('provider_id', 40);
            $table->string('status', 32);
            $table->string('review_reason', 48)->nullable()->index();
            $table->string('txid', 192)->nullable()->index();
            $table->json('details');
            $table->timestamps();
            $table->unique(['mode', 'provider_id']);
            $table->index(['payment_id', 'status']);
        });
        Schema::create('nowpayment_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained('payments');
            $table->unsignedBigInteger('admin_id');
            $table->string('action', 32);
            $table->string('provider_id', 40)->nullable();
            $table->text('reason');
            $table->timestamp('created_at');
            $table->index(['payment_id','id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nowpayment_reviews');
        Schema::dropIfExists('nowpayment_attempts');
    }
};
