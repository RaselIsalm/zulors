<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('ads', function (Blueprint $table) {
            $table->decimal('daily_budget', 12, 2)->nullable();
            $table->unsignedSmallInteger('duration_days')->nullable();
            $table->char('country_code', 2)->nullable();
            $table->string('billing_policy_version', 24)->nullable();
        });

        Schema::create('ad_daily_spend', function (Blueprint $table) {
            $table->foreignId('ad_id')->constrained('ads')->cascadeOnDelete();
            $table->date('day');
            $table->unsignedBigInteger('spent_cents')->default(0);
            $table->primary(['ad_id', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_daily_spend');
        Schema::table('ads', fn (Blueprint $table) => $table->dropColumn([
            'daily_budget', 'duration_days', 'country_code', 'billing_policy_version',
        ]));
    }
};
