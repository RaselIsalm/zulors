import test from 'node:test';
import assert from 'node:assert/strict';
import { hasMessageDateSeparator, isMessageCompacted, messageDateGroup } from '../../resources/js/spa/kernel/helpers/chat/message-presentation.js';

test('message grouping follows the viewer timezone rather than the server generic date', () => {
    const previousZone = process.env.TZ;
    process.env.TZ = 'Asia/Dhaka';
    try {
        const messages = [
            { date: { iso: '2026-12-26T17:59:00.000Z', generic: '2026-12-26' } },
            { date: { iso: '2026-12-26T18:01:00.000Z', generic: '2026-12-26' } },
        ];
        assert.equal(messageDateGroup(messages[0]), '2026-12-26');
        assert.equal(messageDateGroup(messages[1]), '2026-12-27');
        assert.equal(hasMessageDateSeparator(messages, 1), true);
    } finally {
        if (previousZone === undefined) delete process.env.TZ;
        else process.env.TZ = previousZone;
    }
});

test('desktop chat renders consecutive messages from one sender without a second separator', () => {
    const messages = [
        { id: 1, user_id: 7, date: { generic: '2026-12-01' } },
        { id: 2, user_id: 7, date: { generic: '2026-12-01' } },
        { id: 3, user_id: 8, date: { generic: '2026-12-01' } },
        { id: 4, user_id: 8, date: { generic: '2026-12-02' } },
    ];

    assert.equal(hasMessageDateSeparator(messages, 0), true);
    assert.equal(hasMessageDateSeparator(messages, 1), false);
    assert.equal(isMessageCompacted(messages, 1), true);
    assert.equal(isMessageCompacted(messages, 2), false);
    assert.equal(hasMessageDateSeparator(messages, 3), true);
    assert.equal(isMessageCompacted(messages, 3), false);
});
