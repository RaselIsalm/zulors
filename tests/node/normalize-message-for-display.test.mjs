import test from 'node:test';
import assert from 'node:assert/strict';

import { normalizeMessageForDisplay } from '../../resources/js/spa/kernel/helpers/chat/normalize-message-for-display.js';

test('normalizes incomplete cached message fields into render-safe values', () => {
    const message = normalizeMessageForDisplay({
        id: 42,
        type: 'text',
        content: 'Hello',
        relations: null,
        meta: null,
    });

    assert.equal(message.id, 42);
    assert.equal(message.meta.is_deleted, false);
    assert.equal(message.meta.is_translatable, false);
    assert.deepEqual(message.relations.reactions, []);
    assert.deepEqual(message.relations.media, {});
    assert.equal(message.relations.user.name, 'Unknown sender');
    assert.equal(message.relations.participant.color, '#6b7280');
    assert.equal(message.relations.parent, null);
    assert.deepEqual(message.date, {});
});

test('keeps valid message relations and makes reply previews safe', () => {
    const source = {
        type: 'text',
        date: { iso: '2026-12-01T12:00:00Z' },
        meta: { is_deleted: true, is_translatable: true },
        relations: {
            user: { name: 'Rasel' },
            participant: { color: '#123456' },
            reactions: [{ id: 5 }],
            media: { source_url: 'https://cdn.example/photo.jpg' },
            parent: {
                id: 9,
                type: 'image',
                user: { username: 'sender' },
                relations: { media: null },
            },
        },
    };

    const message = normalizeMessageForDisplay(source);

    assert.equal(message.date.iso, source.date.iso);
    assert.equal(message.meta.is_deleted, true);
    assert.deepEqual(message.relations.reactions, source.relations.reactions);
    assert.equal(message.relations.media.source_url, source.relations.media.source_url);
    assert.equal(message.relations.parent.user.name, 'sender');
    assert.equal(message.relations.parent.participant.color, '#6b7280');
    assert.deepEqual(message.relations.parent.relations.media, {});
});
