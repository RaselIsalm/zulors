<?php

use App\Database\Configs\Table;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Table::EVENT_INGESTS, function (Blueprint $table): void {
            $table->id();
            $table->uuid('event_id')->unique();
            $table->string('dedupe_key', 64)->unique();
            $table->unsignedBigInteger('actor_id')->nullable()->index();
            $table->string('event_name', 64)->index();
            $table->string('surface', 32)->index();
            $table->unsignedTinyInteger('payload_version')->default(1);
            $table->string('payload_hash', 64);
            $table->json('payload');
            $table->string('status', 24)->default('pending')->index();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable()->index();
            $table->timestamp('processed_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->foreign('actor_id')->references('id')->on(Table::USERS)->nullOnDelete();
            $table->index(['status', 'next_attempt_at'], 'event_ingests_pending_index');
        });

        Schema::create(Table::PLATFORM_EVENTS, function (Blueprint $table): void {
            $table->id();
            $table->uuid('event_id')->unique();
            $table->unsignedBigInteger('actor_id')->nullable()->index();
            $table->string('event_name', 64)->index();
            $table->string('object_type', 32)->nullable();
            $table->string('object_id', 128)->nullable();
            $table->string('surface', 32)->index();
            $table->string('session_id', 128)->nullable()->index();
            $table->string('playback_session_id', 128)->nullable();
            $table->timestamp('occurred_at')->nullable()->index();
            $table->timestamp('client_event_time')->nullable();
            $table->unsignedTinyInteger('payload_version')->default(1);
            $table->string('model_version', 64)->nullable();
            $table->string('experiment_id', 64)->nullable();
            $table->string('consent_state', 24)->default('unknown');
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->foreign('actor_id')->references('id')->on(Table::USERS)->nullOnDelete();
            $table->index(['actor_id', 'event_name', 'created_at'], 'platform_events_actor_name_created_index');
            $table->index(['object_type', 'object_id', 'event_name'], 'platform_events_object_name_index');
            $table->index(['actor_id', 'object_id', 'playback_session_id'], 'platform_events_playback_session_index');
        });

        Schema::create(Table::EVENT_DEAD_LETTERS, function (Blueprint $table): void {
            $table->id();
            $table->foreignId('event_ingest_id')->constrained(Table::EVENT_INGESTS)->cascadeOnDelete();
            $table->string('reason_code', 64);
            $table->text('reason');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->json('payload')->nullable();
            $table->timestamp('replayed_at')->nullable();
            $table->timestamps();

            $table->index(['reason_code', 'created_at'], 'event_dead_letters_reason_created_index');
        });

        Schema::create(Table::FEATURE_ROLLOUTS, function (Blueprint $table): void {
            $table->id();
            $table->string('feature_key', 120)->unique();
            $table->boolean('enabled')->default(false);
            $table->unsignedTinyInteger('rollout_percentage')->default(0);
            $table->string('model_version', 64)->nullable();
            $table->json('options')->nullable();
            $table->timestamp('kill_switched_at')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->foreign('updated_by')->references('id')->on(Table::USERS)->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Table::FEATURE_ROLLOUTS);
        Schema::dropIfExists(Table::EVENT_DEAD_LETTERS);
        Schema::dropIfExists(Table::PLATFORM_EVENTS);
        Schema::dropIfExists(Table::EVENT_INGESTS);
    }
};
