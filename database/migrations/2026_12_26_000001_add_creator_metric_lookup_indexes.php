<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasIndex('creator_qualified_views', ['content_type', 'content_id', 'qualified_at'])) {
            Schema::table('creator_qualified_views', function (Blueprint $table): void {
                $table->index(['content_type', 'content_id', 'qualified_at'], 'creator_qualified_content_time_idx');
            });
        }

        if (! Schema::hasIndex('creator_story_views', ['creator_id', 'frame_id', 'viewed_at'])) {
            Schema::table('creator_story_views', function (Blueprint $table): void {
                $table->index(['creator_id', 'frame_id', 'viewed_at'], 'creator_story_creator_frame_time_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::table('creator_story_views', function (Blueprint $table): void {
            $table->dropIndex('creator_story_creator_frame_time_idx');
        });
        Schema::table('creator_qualified_views', function (Blueprint $table): void {
            $table->dropIndex('creator_qualified_content_time_idx');
        });
    }
};
