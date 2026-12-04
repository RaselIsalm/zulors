<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('campaign_ad_sets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ad_id')->constrained('ads')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('category', 120)->nullable();
            $table->json('placements');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->unsignedTinyInteger('weight')->default(1);
            $table->boolean('is_default')->default(false);
            $table->boolean('enabled')->default(true);
            $table->timestamps();
        });
        Schema::create('campaign_creative_variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_ad_set_id')->constrained('campaign_ad_sets')->cascadeOnDelete();
            $table->string('headline', 120);
            $table->text('caption');
            $table->string('state', 24)->default('pending');
            $table->string('rejection_reason', 1000)->nullable();
            $table->timestamp('experiment_started_at')->nullable();
            $table->timestamp('experiment_ended_at')->nullable();
            $table->timestamps();
        });
        Schema::table('ad_deliveries', function (Blueprint $table) {
            $table->unsignedBigInteger('campaign_ad_set_id')->nullable();
            $table->unsignedBigInteger('campaign_variant_id')->nullable();
            $table->string('experiment_arm', 1)->nullable();
            $table->index(['campaign_variant_id', 'experiment_arm'], 'campaign_delivery_experiment');
        });
        DB::table('ads')->select('id', 'placement_flags')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('ad_revisions')->whereColumn('draft_ad_id', 'ads.id'))
            ->chunkById(200, function ($ads) {
                $now = now();
                DB::table('campaign_ad_sets')->insert($ads->map(fn ($ad) => [
                    'ad_id' => $ad->id, 'name' => 'Default ad set', 'placements' => $ad->placement_flags ?: '["sidebar"]',
                    'is_default' => true, 'created_at' => $now, 'updated_at' => $now,
                ])->all());
            });
    }

    public function down(): void
    {
        Schema::table('ad_deliveries', function (Blueprint $table) {
            $table->dropIndex('campaign_delivery_experiment');
            $table->dropColumn(['campaign_ad_set_id', 'campaign_variant_id', 'experiment_arm']);
        });
        Schema::dropIfExists('campaign_creative_variants');
        Schema::dropIfExists('campaign_ad_sets');
    }
};
