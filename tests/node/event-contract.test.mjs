import test from 'node:test';
import assert from 'node:assert/strict';
import { normalizeLegacyEvent } from '../../resources/js/spa/kernel/services/events/contract.js';

test('maps existing timeline impression telemetry into the versioned event contract', () => {
    const normalized = normalizeLegacyEvent({
        event_type: 'post_impression',
        post_id: 42,
        session_id: 'home-session',
        feed_type: 'for_you',
        position: 3,
    }, {
        uuid: () => '3b9f7f20-e74a-4b70-9c74-6ce2d2e08625',
        now: () => new Date('2026-11-30T20:00:00.000Z'),
    });

    assert.equal(normalized.event_name, 'impression');
    assert.equal(normalized.object_type, 'post');
    assert.equal(normalized.object_id, '42');
    assert.equal(normalized.surface, 'for_you');
    assert.equal(normalized.session_id, 'home-session');
    assert.equal(normalized.payload_version, 1);
    assert.equal(normalized.metadata.position, 3);
    assert.equal(normalized.metadata.legacy_event_type, 'post_impression');
    assert.match(normalized.event_id, /^[0-9a-f-]{36}$/);
});

test('maps playback completion and keeps playback details in metadata', () => {
    const normalized = normalizeLegacyEvent({
        event_type: 'video_complete',
        post_id: 7,
        media_id: 9,
        session_id: 'feed-session',
        playback_session_id: 'playback-session',
        watch_time_seconds: 18.4,
        duration_seconds: 20,
        completion_rate: 0.92,
        source: 'reels',
    }, { uuid: () => 'd2f3cd7e-3328-4f72-bf4f-f0e23c60ad8e' });

    assert.equal(normalized.event_name, 'completion');
    assert.equal(normalized.surface, 'reels');
    assert.equal(normalized.metadata.media_id, 9);
    assert.equal(normalized.metadata.playback_session_id, 'playback-session');
    assert.equal(normalized.metadata.watch_time_seconds, 18.4);
    assert.equal(normalized.metadata.legacy_event_type, 'video_complete');
    assert.equal(normalized.event_id, normalized.idempotency_key);
});

test('maps negative feedback to hide and preserves explicit object identity', () => {
    const normalized = normalizeLegacyEvent({
        event_type: 'post_not_interested',
        object_type: 'post',
        object_id: 'public-hash',
        surface: 'reels',
        consent_state: 'granted',
    }, { uuid: () => 'e69c2cee-152a-419a-bc34-e84d61c2a3bd' });

    assert.equal(normalized.event_name, 'hide');
    assert.equal(normalized.object_id, 'public-hash');
    assert.equal(normalized.consent_state, 'granted');
});
