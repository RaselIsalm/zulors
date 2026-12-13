<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ad_funding_allocations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('ad_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('cash_cents');
            $table->unsignedBigInteger('reward_cents');
            $table->unsignedBigInteger('spent_before_cents');
            $table->unsignedBigInteger('spent_cents');
            $table->unsignedBigInteger('cash_refunded_cents')->default(0);
            $table->unsignedBigInteger('reward_refunded_cents')->default(0);
            $table->boolean('is_open')->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->timestamps();
            $table->unique(['ad_id', 'is_open']);
        });

        DB::table('ads')->select('id', 'spent_budget', 'funding_metadata')
            ->whereIn('billing_policy_version', ['fixed-view-v1', 'fixed-click-v1', 'fixed-hybrid-v1'])
            ->whereNotNull('funding_metadata')
            ->chunkById(500, function ($ads) {
                $rows = [];
                foreach ($ads as $ad) {
                    $funding = json_decode($ad->funding_metadata, true);
                    if (empty($funding['allocation_id']) || ! empty($funding['settled_at'])) {
                        continue;
                    }

                    $cents = static fn ($amount) => (int) round((float) $amount * 100);
                    $rows[] = [
                        'id' => $funding['allocation_id'],
                        'ad_id' => $ad->id,
                        'cash_cents' => $cents($funding['cash_amount'] ?? 0),
                        'reward_cents' => $cents($funding['reward_amount'] ?? 0),
                        'spent_before_cents' => $cents($funding['spent_at_allocation'] ?? 0),
                        'spent_cents' => max(0, $cents($ad->spent_budget) - $cents($funding['spent_at_allocation'] ?? 0)),
                        'is_open' => true,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                }
                if ($rows) DB::table('ad_funding_allocations')->insert($rows);
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_funding_allocations');
    }
};
