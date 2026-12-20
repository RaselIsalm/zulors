<?php

use App\Database\Configs\Table;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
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
            $table->index(['creator_id', 'reason_code', 'occurred_at']);
            $table->index(['content_type', 'content_id', 'occurred_at']);
        });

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
            $table->index(['creator_id', 'interaction_type', 'occurred_at']);
            $table->index(['post_id', 'interaction_type', 'occurred_at']);
        });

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
            $table->index(['creator_id', 'viewer_id', 'reason_code']);
        });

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
            $table->index(['creator_id', 'status', 'created_at']);
        });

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

    public function down(): void
    {
        Schema::dropIfExists('creator_earning_adjustments');
        Schema::dropIfExists('creator_earning_appeals');
        Schema::dropIfExists('creator_traffic_flags');
        Schema::dropIfExists('creator_post_interactions');
        Schema::dropIfExists('creator_view_rejections');
    }
};
