<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('feed_seen_summaries', function (Blueprint $table) {
            $table->index(
                ['user_id', 'last_seen_at', 'exposures_count', 'post_id'],
                'feed_seen_rotation_order_index'
            );
        });
    }

    public function down(): void
    {
        Schema::table('feed_seen_summaries', function (Blueprint $table) {
            $table->dropIndex('feed_seen_rotation_order_index');
        });
    }
};
