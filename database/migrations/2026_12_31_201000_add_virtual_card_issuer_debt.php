<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('wallets', fn (Blueprint $table) => $table->unsignedBigInteger('virtual_card_debt_cents')->default(0));
    }

    public function down(): void
    {
        Schema::table('wallets', fn (Blueprint $table) => $table->dropColumn('virtual_card_debt_cents'));
    }
};
