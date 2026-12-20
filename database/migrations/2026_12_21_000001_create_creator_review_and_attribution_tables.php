<?php

use App\Database\Configs\Table;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('creator_view_rejections')) {
            Schema::create('creator_view_rejections', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('creator_id')->constrained(Table::USERS)->cascadeOnDelete();
                $table->foreignId('viewer_id')->nullable()->constrained(Table::USERS)->nullOnDelete();
                $table->string('content_type', 16);
                $table->unsignedBigInteger('content_id');
                $table->string('reason_code', 48);
                $table->string('source', 32)->default('feed');
                $table->json('metadata')->nullable();
                $table->timestamp('occurred_at');
                $table->timestamps();
                $table->index(['creator_id', 'reason_code', 'occurred_at'], 'creator_rejection_reason_time_idx');
                $table->index(['content_type', 'content_id', 'occurred_at'], 'creator_rejection_content_time_idx');
            });
        }

        if (! Schema::hasTable('creator_post_interactions')) {
            Schema::create('creator_post_interactions', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('creator_id')->constrained(Table::USERS)->cascadeOnDelete();
                $table->foreignId('actor_id')->nullable()->constrained(Table::USERS)->nullOnDelete();
                $table->unsignedBigInteger('post_id');
                $table->string('interaction_type', 24);
                $table->string('source', 32)->default('unknown');
                $table->string('session_id', 128)->nullable();
                $table->timestamp('occurred_at');
                $table->timestamps();
                $table->index(['creator_id', 'interaction_type', 'occurred_at'], 'creator_interaction_creator_time_idx');
                $table->index(['post_id', 'interaction_type', 'occurred_at'], 'creator_interaction_post_time_idx');
            });
        }

        if (! Schema::hasTable('creator_traffic_flags')) {
            Schema::create('creator_traffic_flags', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('creator_id')->constrained(Table::USERS)->cascadeOnDelete();
                $table->foreignId('viewer_id')->nullable()->constrained(Table::USERS)->nullOnDelete();
                $table->string('reason_code', 48);
                $table->unsignedInteger('event_count')->default(0);
                $table->string('status', 24)->default('open');
                $table->text('reviewer_note')->nullable();
                $table->foreignId('reviewed_by')->nullable()->constrained(Table::USERS)->nullOnDelete();
                $table->timestamp('reviewed_at')->nullable();
                $table->timestamps();
                $table->index(['status', 'created_at']);
                $table->index(['creator_id', 'viewer_id', 'reason_code'], 'creator_traffic_creator_viewer_reason_idx');
            });
        }

        if (! Schema::hasTable('creator_earning_appeals')) {
            Schema::create('creator_earning_appeals', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('creator_id')->constrained(Table::USERS)->cascadeOnDelete();
                $table->unsignedBigInteger('period_id')->nullable();
                $table->unsignedBigInteger('content_id')->nullable();
                $table->text('reason');
                $table->text('evidence')->nullable();
                $table->string('status', 24)->default('pending');
                $table->text('admin_note')->nullable();
                $table->foreignId('reviewed_by')->nullable()->constrained(Table::USERS)->nullOnDelete();
                $table->timestamp('reviewed_at')->nullable();
                $table->timestamps();
                $table->index(['creator_id', 'status', 'created_at'], 'creator_appeal_status_time_idx');
            });
        }

        if (! Schema::hasTable('creator_earning_adjustments')) {
            Schema::create('creator_earning_adjustments', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('creator_id')->constrained(Table::USERS)->cascadeOnDelete();
                $table->unsignedBigInteger('period_id')->nullable();
                $table->bigInteger('amount_cents');
                $table->string('currency', 8);
                $table->text('reason');
                $table->foreignId('created_by')->constrained(Table::USERS)->cascadeOnDelete();
                $table->string('idempotency_key', 160)->unique();
                $table->timestamps();
                $table->index(['creator_id', 'created_at']);
            });
        }

        $this->ensureIndex('creator_view_rejections', ['creator_id', 'reason_code', 'occurred_at'], 'creator_rejection_reason_time_idx');
        $this->ensureIndex('creator_view_rejections', ['content_type', 'content_id', 'occurred_at'], 'creator_rejection_content_time_idx');
        $this->ensureIndex('creator_post_interactions', ['creator_id', 'interaction_type', 'occurred_at'], 'creator_interaction_creator_time_idx');
        $this->ensureIndex('creator_post_interactions', ['post_id', 'interaction_type', 'occurred_at'], 'creator_interaction_post_time_idx');
    }

    private function ensureIndex(string $table, array $columns, string $name): void
    {
        if (! Schema::hasIndex($table, $columns)) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($columns, $name));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('creator_earning_adjustments');
        Schema::dropIfExists('creator_earning_appeals');
        Schema::dropIfExists('creator_traffic_flags');
        Schema::dropIfExists('creator_post_interactions');
        Schema::dropIfExists('creator_view_rejections');
    }
};
