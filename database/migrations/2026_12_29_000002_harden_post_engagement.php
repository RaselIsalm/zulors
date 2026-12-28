<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('ads', function (Blueprint $table) {
            $table->timestamp('engagement_initialized_at')->nullable();
        });
        DB::table('ads')->whereNotNull('engagement_post_id')->update(['engagement_initialized_at' => now()]);
        Schema::table('posts', function (Blueprint $table) {
            $table->unsignedBigInteger('engagement_version')->default(0);
            $table->unsignedBigInteger('historical_views')->nullable();
            $table->timestamp('views_verified_since')->nullable();
        });
        Schema::create('post_mutation_receipts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('actor_id');
            $table->uuid('mutation_id');
            $table->unsignedBigInteger('post_id');
            $table->string('request_hash', 64);
            $table->unsignedSmallInteger('response_status');
            $table->longText('response_body');
            $table->timestamp('created_at');
            $table->unique(['actor_id', 'mutation_id']);
        });
        Schema::create('post_campaign_outbox', function (Blueprint $table) {
            $table->id();
            $table->uuid('event_id')->unique();
            $table->unsignedBigInteger('actor_id');
            $table->unsignedBigInteger('post_id');
            $table->unsignedBigInteger('ad_id');
            $table->string('delivery_id', 64);
            $table->string('placement', 32);
            $table->string('event_type', 24);
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('processed_at')->nullable()->index();
            $table->timestamp('next_attempt_at')->nullable()->index();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });
        Schema::create('post_view_receipts', function (Blueprint $table) {
            $table->id();
            $table->uuid('event_id')->unique();
            $table->uuid('exposure_id');
            $table->unsignedBigInteger('post_id')->index();
            $table->string('viewer_key', 96);
            $table->string('surface', 32);
            $table->timestamp('qualified_at')->index();
            $table->boolean('counted')->default(false);
            $table->unique(['post_id', 'viewer_key', 'exposure_id'], 'post_view_exposure_unique');
            $table->index(['post_id', 'viewer_key', 'qualified_at'], 'post_view_window');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('post_view_receipts');
        Schema::dropIfExists('post_campaign_outbox');
        Schema::dropIfExists('post_mutation_receipts');
        Schema::table('posts', fn (Blueprint $table) => $table->dropColumn(['engagement_version', 'historical_views', 'views_verified_since']));
        Schema::table('ads', fn (Blueprint $table) => $table->dropColumn('engagement_initialized_at'));
    }
};
