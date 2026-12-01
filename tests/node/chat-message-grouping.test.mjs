import test from 'node:test';
import assert from 'node:assert/strict';
import { hasMessageDateSeparator, isMessageCompacted } from '../../resources/js/spa/kernel/helpers/chat/message-presentation.js';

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
