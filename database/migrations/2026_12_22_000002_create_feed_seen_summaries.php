<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('feed_seen_summaries', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('post_id');
            $table->timestamp('last_seen_at');
            $table->unsignedInteger('exposures_count')->default(1);
            $table->primary(['user_id', 'post_id']);
            $table->index(['user_id', 'last_seen_at']);
            $table->index('last_seen_at');
        });
        Schema::create('feed_exposures', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('post_id');
            $table->string('exposure_key', 64);
            $table->timestamp('occurred_at');
            $table->primary(['user_id', 'post_id', 'exposure_key']);
            $table->index('occurred_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feed_exposures');
        Schema::dropIfExists('feed_seen_summaries');
    }
};
