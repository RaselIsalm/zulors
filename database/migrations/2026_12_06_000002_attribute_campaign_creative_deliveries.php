<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('ads', function (Blueprint $table) {
            $table->json('delivery_schedule')->nullable();
            $table->json('utm_parameters')->nullable();
        });
        Schema::table('ad_deliveries', function (Blueprint $table) {
            $table->unsignedBigInteger('creative_asset_id')->nullable();
            $table->char('approved_creative_version', 64)->nullable();
            $table->index(['ad_id', 'placement', 'creative_asset_id'], 'ad_deliveries_creative_metrics');
        });
        Schema::table('campaign_creative_variants', function (Blueprint $table) {
            $table->unsignedBigInteger('creative_asset_id')->nullable();
        });
        Schema::table('ad_messenger_attributions', function (Blueprint $table) {
            $table->uuid('delivery_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('ads', fn (Blueprint $table) => $table->dropColumn(['delivery_schedule', 'utm_parameters']));
        Schema::table('ad_messenger_attributions', function (Blueprint $table) {
            $table->dropIndex(['delivery_id']);
            $table->dropColumn('delivery_id');
        });
        Schema::table('campaign_creative_variants', fn (Blueprint $table) => $table->dropColumn('creative_asset_id'));
        Schema::table('ad_deliveries', function (Blueprint $table) {
            $table->dropIndex('ad_deliveries_creative_metrics');
            $table->dropColumn(['creative_asset_id', 'approved_creative_version']);
        });
    }
};
