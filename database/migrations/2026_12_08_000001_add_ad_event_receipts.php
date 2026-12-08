<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ad_events', function (Blueprint $table) {
            $table->uuid('event_id')->nullable();
            $table->unique(['delivery_id', 'event_id'], 'ad_event_delivery_receipt');
        });
    }

    public function down(): void
    {
        Schema::table('ad_events', function (Blueprint $table) {
            $table->dropUnique('ad_event_delivery_receipt');
            $table->dropColumn('event_id');
        });
    }
};
