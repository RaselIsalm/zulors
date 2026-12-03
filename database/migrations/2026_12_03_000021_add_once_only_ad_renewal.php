<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('ads', function (Blueprint $table) {
            $table->boolean('renew_once')->default(false);
            $table->string('renewal_outcome', 32)->nullable();
            $table->dateTime('renewal_at')->nullable();
            $table->dateTime('renewal_warned_at')->nullable();
            $table->index(['renew_once', 'renewal_outcome', 'end_at'], 'ads_renewal_due_index');
        });
    }

    public function down(): void
    {
        Schema::table('ads', function (Blueprint $table) {
            $table->dropIndex('ads_renewal_due_index');
            $table->dropColumn(['renew_once', 'renewal_outcome', 'renewal_at', 'renewal_warned_at']);
        });
    }
};
