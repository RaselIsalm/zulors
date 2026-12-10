<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ads', function (Blueprint $table) {
            $table->decimal('price_per_click', 10, 2)->nullable();
        });

        Schema::table('ad_events', function (Blueprint $table) {
            $table->unsignedInteger('charged_cents')->default(0);
            $table->string('billing_allocation_id', 36)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ad_events', fn (Blueprint $table) => $table->dropColumn(['charged_cents', 'billing_allocation_id']));
        Schema::table('ads', fn (Blueprint $table) => $table->dropColumn('price_per_click'));
    }
};
