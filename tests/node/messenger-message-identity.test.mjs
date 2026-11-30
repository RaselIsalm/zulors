import test from 'node:test';
import assert from 'node:assert/strict';
import { findMatchingMessageIndex, mergeMessageLists, movePendingMediaToEnd } from '../../resources/js/spa/kernel/helpers/chat/message-identity.js';
import { canOpenStory } from '../../resources/js/spa/kernel/helpers/story/can-open-story.js';
import { formatMessageDateSeparator } from '../../resources/js/spa/kernel/helpers/chat/message-presentation.js';

const local = (uid, media = false) => ({
    id: `local-${uid}`, date: { iso: '2026-11-30T10:00:00Z' },
    meta: { client_uid: uid, local_outgoing: { pending: true, media } },
    relations: { media: media ? { source_url: 'blob:preview-1', preview_url: 'blob:preview-1' } : null },
});
const server = (id, uid) => ({ id, date: { iso: '2026-11-30T10:00:01Z' }, meta: { client_uid: uid } });

test('optimistic, websocket, HTTP and refresh copies keep one canonical message', () => {
    const message = server(42, 'send-42');
    const merged = mergeMessageLists([local('send-42')], [message, { ...message }, local('send-42')]);
    assert.equal(merged.length, 1);
    assert.equal(merged[0].id, 42);
    assert.equal(findMatchingMessageIndex(merged, local('send-42')), 0);
});

test('canonical replacement releases a local media preview once', () => {
    const revoked = [];
    const previousUrl = globalThis.URL;
    globalThis.URL = { revokeObjectURL: url => revoked.push(url) };
    try {
        const merged = mergeMessageLists([local('upload-1', true)], [server(7, 'upload-1')]);
        assert.equal(merged.length, 1);
        assert.deepEqual(revoked, ['blob:preview-1']);
    } finally { globalThis.URL = previousUrl; }
});

test('pending media stays below messages sent after it', () => {
    const pendingMedia = {
        ...local('upload-order', true),
        type: 'image',
        meta: {
            ...local('upload-order', true).meta,
            message_order: Date.parse('2026-11-30T10:00:03Z') * 1000,
        },
    };
    const hello = { id: 10, date: { iso: '2026-11-30T10:00:01Z' }, meta: {} };
    const hi = { id: 11, date: { iso: '2026-11-30T10:00:02Z' }, meta: {} };
    const canonicalMedia = {
        id: 12,
        date: { iso: '2026-11-30T09:59:00Z' },
        meta: { client_uid: 'upload-order' },
    };

    const merged = mergeMessageLists(
        movePendingMediaToEnd([pendingMedia, hello, hi]),
        [canonicalMedia, hello, hi],
    );

    assert.deepEqual(merged.map(message => message.id), [10, 11, 12]);
    assert.equal(merged[2].meta.message_order, pendingMedia.meta.message_order);
});

test('appending a new message moves pending media to the conversation bottom', () => {
    const pendingMedia = { ...local('upload-bottom', true), type: 'image' };
    const hello = { id: 21, date: { iso: '2026-11-30T10:00:01Z' }, meta: {} };

    assert.deepEqual(
        movePendingMediaToEnd([pendingMedia, hello]).map(message => message.id),
        [21, 'local-upload-bottom'],
    );
});

test('story opening requires a valid unexpired story link', () => {
    const story = { type: 'story', story_uuid: 'b71b7b0c-1d89-46d9-8d6d-e1d8d4a56c8f', can_open: true,
        expires_at: new Date(Date.now() + 60_000).toISOString() };
    assert.equal(canOpenStory(story), true);
    assert.equal(canOpenStory({ ...story, can_open: false }), false);
    assert.equal(canOpenStory({ ...story, story_uuid: '' }), false);
    assert.equal(canOpenStory({ ...story, expires_at: new Date(Date.now() - 1000).toISOString() }), false);
});

test('older date separators show a calendar date without a clock', () => {
    const label = formatMessageDateSeparator('2020-01-02T12:34:56Z');
    assert.match(label, /2020/);
    assert.doesNotMatch(label, /:/);
});
