<?php

use App\Database\Configs\Table;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('creator_monetization_applications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained(Table::USERS)->cascadeOnDelete();
            $table->string('status', 24)->default('pending');
            $table->unsignedInteger('followers_at_application');
            $table->text('review_reason')->nullable();
            $table->timestamp('applied_at');
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'applied_at']);
        });

        Schema::create('creator_qualified_views', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('creator_id')->constrained(Table::USERS)->cascadeOnDelete();
            $table->foreignId('viewer_id')->constrained(Table::USERS)->cascadeOnDelete();
            $table->string('content_type', 16);
            $table->unsignedBigInteger('content_id');
            $table->string('currency', 8);
            $table->date('view_date');
            $table->string('source', 32)->default('feed');
            $table->timestamp('qualified_at');
            $table->timestamps();
            $table->index(['viewer_id', 'content_type', 'content_id', 'qualified_at'], 'creator_qualified_view_recent_index');
            $table->index(['creator_id', 'qualified_at']);
            $table->index(['currency', 'qualified_at']);
            $table->index(['content_type', 'content_id']);
        });

        Schema::create('creator_story_view_sessions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('viewer_id')->constrained(Table::USERS)->cascadeOnDelete();
            $table->unsignedBigInteger('frame_id');
            $table->timestamp('started_at');
            $table->timestamp('completed_at')->nullable();
            $table->index(['viewer_id', 'frame_id', 'started_at']);
        });

        Schema::create('creator_story_views', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('creator_id')->constrained(Table::USERS)->cascadeOnDelete();
            $table->foreignId('viewer_id')->constrained(Table::USERS)->cascadeOnDelete();
            $table->unsignedBigInteger('frame_id');
            $table->timestamp('viewed_at');
            $table->unique(['frame_id', 'viewer_id']);
            $table->index(['creator_id', 'viewed_at']);
        });

        Schema::create('creator_story_contents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('creator_id')->constrained(Table::USERS)->cascadeOnDelete();
            $table->unsignedBigInteger('frame_id')->unique();
            $table->string('type', 16);
            $table->text('caption')->nullable();
            $table->timestamp('published_at');
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
            $table->index(['creator_id', 'published_at']);
        });

        Schema::create('creator_monetization_periods', function (Blueprint $table): void {
            $table->id();
            $table->date('period_start');
            $table->string('currency', 8);
            $table->unsignedBigInteger('budget_cents');
            $table->unsignedBigInteger('qualified_views')->default(0);
            $table->timestamp('settled_at')->nullable();
            $table->timestamps();
            $table->unique(['period_start', 'currency']);
        });

        Schema::create('creator_monetization_earnings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('period_id')->constrained('creator_monetization_periods')->cascadeOnDelete();
            $table->foreignId('creator_id')->constrained(Table::USERS)->cascadeOnDelete();
            $table->unsignedBigInteger('qualified_views');
            $table->unsignedBigInteger('amount_cents');
            $table->timestamp('credited_at')->nullable();
            $table->timestamps();
            $table->unique(['period_id', 'creator_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('creator_monetization_earnings');
        Schema::dropIfExists('creator_monetization_periods');
        Schema::dropIfExists('creator_qualified_views');
        Schema::dropIfExists('creator_story_views');
        Schema::dropIfExists('creator_story_contents');
        Schema::dropIfExists('creator_story_view_sessions');
        Schema::dropIfExists('creator_monetization_applications');
    }
};
