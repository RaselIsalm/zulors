<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('wallets', function (Blueprint $table) {
            $table->unsignedBigInteger('virtual_card_reserved_cents')->default(0);
        });

        Schema::create('virtual_card_profiles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            $table->string('provider_id')->nullable()->unique();
            $table->string('status')->index();
            $table->text('submission')->nullable();
            $table->timestamp('consented_at');
            $table->timestamps();
        });

        Schema::create('virtual_cards', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('wallet_id')->index();
            $table->uuid('client_request_id');
            $table->unique(['user_id', 'client_request_id']);
            $table->string('provider_id')->nullable()->unique();
            $table->string('status')->index();
            $table->string('nickname', 50);
            $table->string('purpose');
            $table->unsignedBigInteger('limit_cents');
            $table->string('interval');
            $table->unsignedBigInteger('fee_cents');
            $table->json('program');
            $table->string('name_on_card')->nullable();
            $table->string('brand', 24)->nullable();
            $table->char('last_four', 4)->nullable();
            $table->string('issue')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();
        });

        Schema::create('virtual_card_reservations', function (Blueprint $table) {
            $table->string('reference', 150)->primary();
            $table->uuid('card_id')->index();
            $table->unsignedBigInteger('wallet_id')->index();
            $table->unsignedBigInteger('held_cents')->default(0);
        });

        Schema::create('virtual_card_transactions', function (Blueprint $table) {
            $table->string('id', 100)->primary();
            $table->uuid('card_id')->index();
            $table->string('status');
            $table->string('merchant')->nullable();
            $table->char('currency', 3)->nullable();
            $table->unsignedBigInteger('amount_cents')->default(0);
            $table->unsignedBigInteger('debited_cents')->default(0);
            $table->unsignedBigInteger('credited_cents')->default(0);
            $table->string('issue')->nullable();
            $table->timestamp('occurred_at')->nullable();
            $table->timestamp('provider_updated_at')->nullable();
            $table->timestamps();
        });

        Schema::create('virtual_card_receipts', function (Blueprint $table) {
            $table->string('id', 150)->primary();
            $table->string('resource_id', 100);
            $table->string('kind', 40);
            $table->string('result', 40)->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
            $table->index(['kind', 'processed_at']);
        });
    }

    public function down(): void
    {
        foreach (['receipts', 'transactions', 'reservations', 'cards', 'profiles'] as $name) {
            Schema::dropIfExists($name === 'cards' ? 'virtual_cards' : 'virtual_card_'.$name);
        }
        Schema::table('wallets', fn (Blueprint $table) => $table->dropColumn('virtual_card_reserved_cents'));
    }
};
