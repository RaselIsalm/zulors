<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('virtual_cards', function (Blueprint $table) {
            $table->boolean('wallet_auto_frozen')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('virtual_cards', fn (Blueprint $table) => $table->dropColumn('wallet_auto_frozen'));
    }
};
