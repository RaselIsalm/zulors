<?php

namespace Tests\Feature;

use App\Enums\NotificationType;
use App\Enums\User\UserRole;
use App\Enums\User\UserStatus;
use App\Enums\User\UserType;
use App\Models\EventIngest;
use App\Models\EventDeadLetter;
use App\Models\PlatformEvent;
use App\Models\User;
use App\Models\UserNotificationSettings;
use App\Services\Events\EventIngestionService;
use App\Services\Features\FeatureRolloutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class EventIngestionTest extends TestCase
{
    use RefreshDatabase;

    public function test_event_api_persists_raw_event_and_processing_is_idempotent(): void
    {
        $viewer = $this->createUser('event-pipeline-viewer');
        Queue::fake();
        $payload = $this->eventPayload('impression', 'event-idempotency-0001');

        $first = $this->actingAs($viewer)->withoutMiddleware()->postJson('/api/events', ['events' => [$payload]])
            ->assertOk()
            ->assertJsonCount(1, 'data.accepted');
        $this->assertSame($payload['event_id'], $first->json('data.accepted.0'));

        $ingest = EventIngest::query()->firstOrFail();
        $this->assertSame('pending', $ingest->status);
        $this->assertSame($payload['event_id'], $ingest->event_id);

        app(EventIngestionService::class)->process($ingest);
        app(EventIngestionService::class)->process($ingest->fresh());

        $this->assertSame(1, PlatformEvent::query()->count());
        $this->assertSame('processed', $ingest->fresh()->status);

        $this->actingAs($viewer)->withoutMiddleware()->postJson('/api/events', ['events' => [$payload]])
            ->assertOk()
            ->assertJsonCount(1, 'data.duplicates');
        $this->assertSame(1, EventIngest::query()->count());
    }

    public function test_reusing_idempotency_key_with_changed_payload_is_rejected(): void
    {
        $viewer = $this->createUser('event-conflict-viewer');
        Queue::fake();
        $payload = $this->eventPayload('impression', 'event-idempotency-0002');
        $this->actingAs($viewer)->withoutMiddleware()->postJson('/api/events', ['events' => [$payload]])->assertOk();

        $payload['event_name'] = 'hide';
        $this->actingAs($viewer)->withoutMiddleware()->postJson('/api/events', ['events' => [$payload]])
            ->assertOk()
            ->assertJsonPath('data.rejected.0.reason', 'idempotency_conflict');
        $this->assertSame(1, EventIngest::query()->count());
    }

    public function test_denied_consent_is_rejected_and_sensitive_metadata_is_not_stored(): void
    {
        $viewer = $this->createUser('event-consent-viewer');
        Queue::fake();
        $denied = $this->eventPayload('search', 'event-idempotency-0003');
        $denied['consent_state'] = 'denied';
        $this->actingAs($viewer)->withoutMiddleware()->postJson('/api/events', ['events' => [$denied]])
            ->assertOk()
            ->assertJsonPath('data.rejected.0.reason', 'consent_denied');

        $allowed = $this->eventPayload('search', 'event-idempotency-0004');
        $allowed['metadata'] = ['query' => 'private search', 'position' => 4, 'watch_time_seconds' => 3.2];
        $this->actingAs($viewer)->withoutMiddleware()->postJson('/api/events', ['events' => [$allowed]])->assertOk();
        $ingest = EventIngest::query()->firstOrFail();
        $this->assertSame(['position' => 4, 'watch_time_seconds' => 3.2], $ingest->payload['metadata']);
    }

    public function test_ingestion_requires_authentication_and_dead_letters_can_be_replayed(): void
    {
        $this->postJson('/api/events', ['events' => [$this->eventPayload('impression', 'event-unauth-0001')]])
            ->assertUnauthorized();

        $viewer = $this->createUser('event-dlq-viewer');
        Queue::fake();
        $this->actingAs($viewer)->withoutMiddleware()->postJson('/api/events', [
            'events' => [$this->eventPayload('impression', 'event-dlq-0001')],
        ])->assertOk();

        $ingest = EventIngest::query()->firstOrFail();
        app(EventIngestionService::class)->markDead($ingest, new RuntimeException('temporary processor failure'));
        $deadLetter = EventDeadLetter::query()->firstOrFail();
        $this->assertSame('dead', $ingest->fresh()->status);

        $this->artisan('events:replay-dead-letter', ['id' => $deadLetter->id])->assertExitCode(0);
        $this->assertSame('pending', $ingest->fresh()->status);
        $this->assertNotNull($deadLetter->fresh()->replayed_at);
    }

    public function test_feature_rollout_supports_percentage_and_instant_kill_switch(): void
    {
        Cache::flush();
        config(['features.reels_ranking_v2.enabled' => true]);
        $service = app(FeatureRolloutService::class);

        $this->assertTrue($service->enabled('reels_ranking_v2', 42));
        $service->update('reels_ranking_v2', true, 0, null, 'reels_v2_test');
        $this->assertFalse($service->enabled('reels_ranking_v2', 42));
        $service->update('reels_ranking_v2', true, 100, null, 'reels_v2_test');
        $this->assertTrue($service->enabled('reels_ranking_v2', 42));
        $service->kill('reels_ranking_v2');
        $this->assertFalse($service->enabled('reels_ranking_v2', 42));
        Cache::forget('feature-rollout:reels_ranking_v2');
    }

    public function test_reels_playback_rollouts_share_a_cohort(): void
    {
        $service = app(FeatureRolloutService::class);
        $service->update('reels_compact_feed', true, 10);
        $service->update('reels_home_handoff', true, 10);
        $service->update('reels_smooth_playback', true, 10);
        foreach(range(1, 100) as $userId) {
            $this->assertSame($service->enabled('reels_compact_feed', $userId), $service->enabled('reels_home_handoff', $userId));
            $this->assertSame($service->enabled('reels_compact_feed', $userId), $service->enabled('reels_smooth_playback', $userId));
        }
        $service->update('reels_compact_feed', true, 100);
        $service->kill('reels_home_handoff');
        $this->assertTrue($service->enabled('reels_compact_feed', 42));
        $this->assertFalse($service->enabled('reels_home_handoff', 42));
    }

    private function eventPayload(string $eventName, string $idempotencyKey): array
    {
        return [
            'event_id' => (string) \Illuminate\Support\Str::uuid(),
            'idempotency_key' => $idempotencyKey,
            'event_name' => $eventName,
            'object_type' => 'post',
            'object_id' => 'post-public-id',
            'surface' => 'feed',
            'session_id' => 'event-test-session',
            'payload_version' => 1,
            'consent_state' => 'granted',
            'metadata' => [],
        ];
    }

    private function createUser(string $username): User
    {
        $user = User::query()->create([
            'first_name' => 'Test', 'last_name' => 'User', 'username' => $username,
            'caption' => '@'.$username, 'email' => $username.'@example.com', 'phone' => '',
            'website' => '', 'bio' => '', 'country' => null, 'city' => null, 'birth_day' => null,
            'birth_month' => null, 'birth_year' => null, 'age' => null, 'gender' => 'male',
            'last_active' => now()->timestamp, 'language' => 'en', 'avatar' => null, 'cover' => null,
            'verified' => false, 'tips' => [], 'email_verified_at' => now(),
            'password' => Hash::make('password'), 'role' => UserRole::USER, 'theme' => 'light',
            'publications_count' => 0, 'followers_count' => 0, 'following_count' => 0,
            'status' => UserStatus::ACTIVE, 'type' => UserType::AUTHOR,
        ]);

        UserNotificationSettings::query()->create(['user_id' => $user->id, 'type' => NotificationType::EMAIL]);
        UserNotificationSettings::query()->create(['user_id' => $user->id, 'type' => NotificationType::PUSH]);

        return $user;
    }
}
