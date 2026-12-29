<?php

namespace App\Services\Events;

use App\Jobs\Events\ProcessEventIngest;
use App\Models\EventDeadLetter;
use App\Models\EventIngest;
use App\Models\PlatformEvent;
use App\Models\Media;
use App\Models\Post;
use App\Models\User;
use App\Events\User\Creator\CreatorDashboardUpdatedEvent;
use App\Services\Timeline\FeedTelemetryService;
use App\Services\Timeline\VideoIntelligenceService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class EventIngestionService
{
    public const EVENT_NAMES = [
        'ad_render', 'ad_first_frame', 'ad_exposure', 'ad_playback_error',
        'qualified_view',
        'impression',
        'view_start',
        'playback_start',
        'view_3s',
        'completion',
        'like',
        'comment',
        'share',
        'save',
        'follow',
        'hide',
        'report',
        'search',
    ];

    public function ingest(User|int|null $actor, array $events): array
    {
        $actorId = $actor instanceof User ? $actor->id : ($actor ? (int) $actor : null);
        $accepted = [];
        $duplicates = [];
        $rejected = [];

        foreach ($events as $index => $input) {
            try {
                $canonical = $this->canonicalize($input, $actorId);
                $result = $this->store($canonical);

                if ($result['status'] === 'duplicate') {
                    $duplicates[] = $canonical['event_id'];
                } else {
                    $accepted[] = $canonical['event_id'];
                }
            } catch (RuntimeException $exception) {
                $rejected[] = [
                    'index' => $index,
                    'event_id' => data_get($input, 'event_id'),
                    'reason' => $exception->getMessage(),
                ];
            }
        }

        return compact('accepted', 'duplicates', 'rejected');
    }

    public function process(EventIngest $ingest): void
    {
        $creatorId = DB::transaction(function () use ($ingest): ?int {
            $locked = EventIngest::query()->whereKey($ingest->id)->lockForUpdate()->first();

            if (! $locked || $locked->status === 'processed') {
                return null;
            }

            if ($locked->status === 'dead') {
                return null;
            }

            $payload = (array) $locked->payload;
            $playbackSessionId = data_get($payload, 'metadata.playback_session_id') ?: data_get($payload, 'session_id');
            $hasPriorPlaybackEvent = filled($playbackSessionId) && PlatformEvent::query()
                ->where('actor_id', $locked->actor_id)
                ->where('object_type', data_get($payload, 'object_type'))
                ->where('object_id', data_get($payload, 'object_id'))
                ->where('playback_session_id', $playbackSessionId)
                ->whereIn('event_name', ['view_start', 'view_3s', 'completion'])
                ->exists();

            PlatformEvent::query()->firstOrCreate(
                ['event_id' => $locked->event_id],
                [
                    'actor_id' => $locked->actor_id,
                    'event_name' => $locked->event_name,
                    'object_type' => data_get($payload, 'object_type'),
                    'object_id' => data_get($payload, 'object_id'),
                    'surface' => $locked->surface,
                    'session_id' => data_get($payload, 'session_id'),
                    'playback_session_id' => $playbackSessionId,
                    'occurred_at' => $this->dateOrNow(data_get($payload, 'occurred_at')),
                    'client_event_time' => $this->dateOrNull(data_get($payload, 'client_event_time')),
                    'payload_version' => (int) data_get($payload, 'payload_version', 1),
                    'model_version' => data_get($payload, 'model_version'),
                    'experiment_id' => data_get($payload, 'experiment_id'),
                    'consent_state' => data_get($payload, 'consent_state', 'unknown'),
                    'metadata' => data_get($payload, 'metadata', []),
                    // Preserve server receipt order even when queued jobs finish out of order.
                    'created_at' => $locked->created_at,
                    'updated_at' => $locked->created_at,
                ]
            );

            $this->projectToTimeline($locked, $payload, $hasPriorPlaybackEvent);

            $creatorId = null;
            if (($payload['object_type'] ?? null) === 'post'
                && is_numeric($payload['object_id'] ?? null)
                && in_array($locked->event_name, ['view_start', 'view_3s', 'completion', 'like', 'comment', 'share', 'save'], true)) {
                $creatorId = Post::query()->whereKey((int) $payload['object_id'])->value('user_id');
            }

            $locked->forceFill([
                'status' => 'processed',
                'processed_at' => now(),
                'last_error' => null,
            ])->save();

            return $creatorId ? (int) $creatorId : null;
        }, 3);

        if ($creatorId) {
            CreatorDashboardUpdatedEvent::dispatchSafely($creatorId);
        }
    }

    public function markDead(EventIngest $ingest, \Throwable $exception): void
    {
        DB::transaction(function () use ($ingest, $exception): void {
            $locked = EventIngest::query()->whereKey($ingest->id)->lockForUpdate()->first();

            if (! $locked || $locked->status === 'processed') {
                return;
            }

            $locked->forceFill([
                'status' => 'dead',
                'last_error' => mb_substr($exception->getMessage(), 0, 5000),
            ])->save();

            EventDeadLetter::query()->create([
                'event_ingest_id' => $locked->id,
                'reason_code' => 'processing_failed',
                'reason' => mb_substr($exception->getMessage(), 0, 5000),
                'attempts' => (int) $locked->attempts,
                'payload' => $locked->payload,
            ]);
        });
    }

    private function store(array $canonical): array
    {
        return DB::transaction(function () use ($canonical): array {
            $existing = EventIngest::query()
                ->where('dedupe_key', $canonical['dedupe_key'])
                ->first();

            if ($existing) {
                if (! hash_equals((string) $existing->payload_hash, (string) $canonical['payload_hash'])) {
                    throw new RuntimeException('idempotency_conflict');
                }

                return ['status' => 'duplicate', 'ingest' => $existing];
            }

            $inserted = DB::table(\App\Database\Configs\Table::EVENT_INGESTS)->insertOrIgnore([
                'event_id' => $canonical['event_id'],
                'dedupe_key' => $canonical['dedupe_key'],
                'actor_id' => $canonical['actor_id'],
                'event_name' => $canonical['event_name'],
                'surface' => $canonical['surface'],
                'payload_version' => $canonical['payload_version'],
                'payload_hash' => $canonical['payload_hash'],
                'payload' => json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'status' => 'pending',
                'attempts' => 0,
                'next_attempt_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $ingest = EventIngest::query()->where('dedupe_key', $canonical['dedupe_key'])->first();

            if (! $ingest) {
                throw new RuntimeException('event_id_conflict');
            }

            if (! $inserted && ! hash_equals((string) $ingest->payload_hash, (string) $canonical['payload_hash'])) {
                throw new RuntimeException('idempotency_conflict');
            }

            if (! $inserted) {
                return ['status' => 'duplicate', 'ingest' => $ingest];
            }

            DB::afterCommit(fn () => $this->dispatchSafely($ingest->id));

            return ['status' => 'accepted', 'ingest' => $ingest];
        });
    }

    private function dispatchSafely(int $id): void
    {
        try {
            ProcessEventIngest::dispatch($id);
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    private function canonicalize(array $input, ?int $actorId): array
    {
        $eventName = trim((string) data_get($input, 'event_name', ''));
        $objectType = trim((string) data_get($input, 'object_type', ''));
        $objectId = trim((string) data_get($input, 'object_id', ''));
        $idempotencyKey = trim((string) data_get($input, 'idempotency_key', ''));
        $surface = trim((string) data_get($input, 'surface', ''));

        if (! in_array($eventName, self::EVENT_NAMES, true)) {
            throw new RuntimeException('invalid_event_name');
        }

        if ($idempotencyKey === '') {
            throw new RuntimeException('missing_idempotency_key');
        }

        if ($objectType === '' || $objectId === '' || $surface === '') {
            throw new RuntimeException('missing_event_identity');
        }

        $canonical = [
            'event_id' => (string) (data_get($input, 'event_id') ?: Str::uuid()),
            'idempotency_key' => mb_substr($idempotencyKey, 0, 128),
            'actor_id' => $actorId,
            'viewer_key' => $actorId ? 'user:'.$actorId : (request()->cookie('device_id') ? 'device:'.request()->cookie('device_id') : null),
            'event_name' => $eventName,
            'object_type' => mb_substr($objectType, 0, 32),
            'object_id' => mb_substr($objectId, 0, 128),
            'surface' => mb_substr($surface, 0, 32),
            'session_id' => $this->nullableString(data_get($input, 'session_id'), 128),
            'occurred_at' => data_get($input, 'occurred_at') ?: now()->toIso8601String(),
            'client_event_time' => data_get($input, 'client_event_time'),
            'payload_version' => max(1, min(255, (int) data_get($input, 'payload_version', 1))),
            'model_version' => $this->nullableString(data_get($input, 'model_version'), 64),
            'experiment_id' => $this->nullableString(data_get($input, 'experiment_id'), 64),
            'consent_state' => $this->nullableString(data_get($input, 'consent_state', 'unknown'), 24) ?: 'unknown',
            'metadata' => $this->safeMetadata(data_get($input, 'metadata', [])),
        ];

        if ($eventName === 'qualified_view' && ! Str::isUuid((string) data_get($canonical, 'metadata.exposure_id'))) throw new RuntimeException('invalid_exposure_id');

        if ($canonical['consent_state'] === 'denied') {
            throw new RuntimeException('consent_denied');
        }

        $canonical['dedupe_key'] = hash('sha256', ($actorId ?: 'guest').'|'.$canonical['idempotency_key']);
        $hashPayload = $canonical;
        unset($hashPayload['event_id'], $hashPayload['occurred_at'], $hashPayload['client_event_time']);
        $canonical['payload_hash'] = hash('sha256', json_encode($hashPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $canonical;
    }

    private function safeMetadata(mixed $input): array
    {
        if (! is_array($input)) {
            return [];
        }

        $allowed = [
            'creative_version', 'reason', 'is_video', 'media_id', 'duration_seconds', 'watch_time_seconds', 'completion_rate',
            'dwell_time_seconds', 'current_time_seconds', 'loop_count', 'position',
            'watch_time_seconds', 'is_playing',
            'viewport_ratio', 'visible_ms', 'first_frame_ms', 'stall_count',
            'swipe_away_ms', '3s_view', '50p_complete', '95p_complete',
            'follow_after_view', 'share_after_view', 'is_muted', 'mute_state',
            'visible_window_index', 'feed_type', 'source', 'refresh_reason',
            'playback_session_id', 'legacy_event_type', 'playback_clock_version', 'exposure_id',
        ];

        return collect($input)
            ->only($allowed)
            ->map(function (mixed $value) {
                if (is_string($value)) {
                    return mb_substr($value, 0, 128);
                }

                if (is_scalar($value) || $value === null) {
                    return $value;
                }

                return null;
            })
            ->all();
    }

    private function projectToTimeline(EventIngest $ingest, array $payload, bool $hasPriorPlaybackEvent = false): void
    {
        if (($payload['object_type'] ?? null) === 'ad_delivery') {
            app(\App\Services\Ad\CampaignDeliveryMeasurement::class)->record($payload, $ingest->actor_id ? User::find($ingest->actor_id) : null);
            return;
        }
        if (($payload['object_type'] ?? null) !== 'post' || ! is_numeric($payload['object_id'] ?? null)) {
            return;
        }

        $post = Post::query()->activeById((int) $payload['object_id'])->with('media')->first();

        if (! $post) {
            return;
        }

        $actor = $ingest->actor_id ? User::find($ingest->actor_id) : null;
        if (($payload['event_name'] ?? null) === 'qualified_view') {
            app(\App\Services\Timeline\PostEngagementService::class)->qualify($payload, $actor);
            return;
        }
        if ($actor && (bool) $actor->is_feed_test_account) {
            // QA still needs its own seen state; its views must not train public
            // engagement/affinity or qualify for creator earnings.
            $seenType = match (data_get($payload, 'event_name')) {
                'impression' => FeedTelemetryService::EVENT_POST_IMPRESSION,
                'hide' => FeedTelemetryService::EVENT_POST_HIDE,
                'playback_start' => VideoIntelligenceService::EVENT_PLAY,
                'view_start', 'view_3s' => VideoIntelligenceService::EVENT_WATCH,
                'completion' => VideoIntelligenceService::EVENT_COMPLETE,
                default => null,
            };
            if ($seenType) {
                $event = new \App\Models\FeedEvent(['user_id' => $actor->id, 'post_id' => $post->id,
                    'event_type' => $seenType, 'session_id' => data_get($payload, 'session_id')]);
                $event->created_at = $ingest->created_at;
                app(\App\Services\Timeline\FeedSeenService::class)->record($event,
                    array_merge((array) data_get($payload, 'metadata', []), [
                        'occurred_at' => data_get($payload, 'occurred_at'),
                        'exposure_id' => data_get($payload, 'metadata.exposure_id')
                            ?: data_get($payload, 'playback_session_id') ?: data_get($payload, 'session_id') ?: 'ingest:'.$ingest->id,
                    ]));
            }
            return;
        }

        $metadata = (array) data_get($payload, 'metadata', []);
        $legacyPayload = array_merge($metadata, [
            'session_id' => data_get($payload, 'session_id'),
            'feed_type' => data_get($payload, 'surface'),
            'source' => data_get($payload, 'surface'),
            'event_type' => data_get($payload, 'event_name'),
            'occurred_at' => data_get($payload, 'occurred_at'),
        ]);

        $eventName = (string) data_get($payload, 'event_name');

        if (in_array($eventName, ['playback_start', 'view_start', 'view_3s', 'completion'], true)) {
            $lastWatch = null;
            if ($post->type?->value === 'video') {
                $playbackSessionId = data_get($metadata, 'playback_session_id') ?: data_get($payload, 'session_id');
                if ($playbackSessionId) {
                    $sessionEvents = PlatformEvent::query()
                        ->where('actor_id', $ingest->actor_id)
                        ->where('object_type', 'post')
                        ->where('object_id', (string) $post->id)
                        ->where('playback_session_id', $playbackSessionId)
                        ->where('created_at', '>=', $ingest->created_at->copy()->subMinutes(30))
                        ->orderBy('created_at')->get();
                    $metadata['server_playback_started_at'] = $sessionEvents->firstWhere('event_name', 'playback_start')?->created_at?->toIso8601String();
                    $metadata['watch_time_seconds'] = $sessionEvents
                        ->whereIn('event_name', ['view_start', 'view_3s', 'completion'])
                        ->sum(fn (PlatformEvent $event): float => max(0, (float) data_get($event->metadata, 'watch_time_seconds', 0)));
                    if ($eventName === 'playback_start') {
                        $lastWatch = $sessionEvents->whereIn('event_name', ['view_start', 'view_3s', 'completion'])->last();
                        if ($lastWatch) {
                            $metadata['duration_seconds'] = data_get($lastWatch->metadata, 'duration_seconds');
                            $metadata['legacy_event_type'] = data_get($lastWatch->metadata, 'legacy_event_type');
                        }
                    }
                }
            }
            if ($eventName !== 'playback_start' || isset($lastWatch)) {
                app(\App\Services\Creator\CreatorMonetizationService::class)->recordQualifiedPostView(
                    $ingest->actor_id,
                    $post,
                    $metadata,
                    (string) data_get($metadata, 'legacy_event_type', ''),
                    $lastWatch?->created_at ?? $ingest->created_at ?? now(),
                );
            }
        }

        if ($eventName === 'impression' || $eventName === 'hide') {
            app(FeedTelemetryService::class)->record($ingest->actor_id, $post, array_merge($legacyPayload, [
                'event_type' => $eventName === 'hide' ? FeedTelemetryService::EVENT_POST_HIDE : FeedTelemetryService::EVENT_POST_IMPRESSION,
            ]), $ingest->created_at);
        }

        if ($eventName === 'view_start' && ($metadata['legacy_event_type'] ?? null) === FeedTelemetryService::EVENT_POST_DWELL) {
            app(FeedTelemetryService::class)->record($ingest->actor_id, $post, array_merge($legacyPayload, [
                'event_type' => FeedTelemetryService::EVENT_POST_DWELL,
            ]), $this->dateOrNow(data_get($payload, 'occurred_at')));
            app(\App\Services\Ad\AdRelevanceSignals::class)->postDwell(
                $ingest->actor_id, $post, $metadata, $ingest->created_at);
        }

        $progressClock = data_get($payload, 'surface') === 'reels' && (int) data_get($legacyPayload, 'playback_clock_version') === 2;
        if (in_array($eventName, ['view_start', 'view_3s', 'completion'], true)
            && ($progressClock || ! ($eventName !== 'completion' && $hasPriorPlaybackEvent))) {
            $mediaId = data_get($metadata, 'media_id');
            $media = $post->media->first(function (Media $item) use ($mediaId): bool {
                return $item->type->isVideo() && (! $mediaId || $item->id === (int) $mediaId);
            });

            if ($media) {
                $legacyEventType = (string) data_get($metadata, 'legacy_event_type', '');
                $mappedType = match (true) {
                    $progressClock && $legacyEventType === 'video_loop' => VideoIntelligenceService::EVENT_LOOP,
                    $progressClock && $legacyEventType === 'video_skip' => VideoIntelligenceService::EVENT_SKIP,
                    $eventName === 'completion' => VideoIntelligenceService::EVENT_COMPLETE,
                    $legacyEventType === 'video_skip' => VideoIntelligenceService::EVENT_SKIP,
                    $legacyEventType === 'video_loop' => VideoIntelligenceService::EVENT_LOOP,
                    $legacyEventType === 'video_play' || ! $hasPriorPlaybackEvent => VideoIntelligenceService::EVENT_PLAY,
                    default => VideoIntelligenceService::EVENT_WATCH,
                };

                app(VideoIntelligenceService::class)->record($ingest->actor_id, $post, $media, array_merge($legacyPayload, [
                    'event_type' => $mappedType,
                ]), $ingest->created_at);
            }
        }
    }

    private function dateOrNow(mixed $value): Carbon
    {
        return $value ? Carbon::parse($value) : now();
    }

    private function dateOrNull(mixed $value): ?Carbon
    {
        return $value ? Carbon::parse($value) : null;
    }

    private function nullableString(mixed $value, int $length): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $length);
    }
}
