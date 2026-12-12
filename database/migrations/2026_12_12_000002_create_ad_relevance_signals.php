<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ad_relevance_signals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('topic', 48);
            $table->string('action', 16);
            $table->unsignedBigInteger('post_id')->default(0);
            $table->smallInteger('weight');
            $table->timestamp('occurred_at')->index();
            $table->index(['user_id', 'action', 'post_id', 'topic', 'occurred_at'], 'ad_relevance_signal_identity');
        });

        Schema::table('user_ad_preferences', function (Blueprint $table) {
            $table->timestamp('interests_reset_at')->nullable();
        });

        Schema::table('ad_deliveries', function (Blueprint $table) {
            $table->index(['viewer_key', 'ad_id', 'served_at'], 'ad_delivery_viewer_served_index');
            $table->string('relevance_arm', 12)->nullable();
            $table->string('delivery_client', 16)->nullable();
            $table->string('account_cohort', 12)->nullable();
        });

        Schema::table('ad_events', function (Blueprint $table) {
            $table->boolean('verified_cta')->default(false);
        });

        Schema::create('ad_relevance_topics', function (Blueprint $table) {
            $table->foreignId('ad_id')->constrained()->cascadeOnDelete();
            $table->string('topic', 48);
            $table->primary(['ad_id', 'topic']);
            $table->index(['topic', 'ad_id']);
        });

        Schema::create('ad_viewer_suppressions', function (Blueprint $table) {
            $table->foreignId('ad_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['ad_id', 'user_id']);
            $table->index(['user_id', 'ad_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_viewer_suppressions');
        Schema::dropIfExists('ad_relevance_topics');
        Schema::table('ad_events', fn (Blueprint $table) => $table->dropColumn('verified_cta'));
        Schema::table('ad_deliveries', function (Blueprint $table) {
            $table->dropIndex('ad_delivery_viewer_served_index');
            $table->dropColumn(['relevance_arm', 'delivery_client', 'account_cohort']);
        });
        Schema::table('user_ad_preferences', fn (Blueprint $table) => $table->dropColumn('interests_reset_at'));
        Schema::dropIfExists('ad_relevance_signals');
    }
};
