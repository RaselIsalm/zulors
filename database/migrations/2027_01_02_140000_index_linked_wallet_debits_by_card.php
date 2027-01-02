<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('linked_wallet_debits', function (Blueprint $table) {
            $table->index(['card_id', 'created_at'], 'linked_debits_card_history');
        });
    }

    public function down(): void
    {
        Schema::table('linked_wallet_debits', function (Blueprint $table) {
            $table->dropIndex('linked_debits_card_history');
        });
    }
};
