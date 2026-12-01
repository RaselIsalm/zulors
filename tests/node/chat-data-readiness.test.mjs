import test from 'node:test';
import assert from 'node:assert/strict';
import { hasConversationDetails } from '../../resources/js/spa/kernel/helpers/chat/chat-data-readiness.js';

const chatId = 'aa19c92b-7002-4214-b0ad-c024260bf187';

test('inbox preview cannot render the desktop conversation details', () => {
    const inboxPreview = {
        chat_id: chatId,
        type: 'direct',
        chat_info: { id: 1, name: 'Friend', avatar_url: '/avatar.png' },
    };

    assert.equal(hasConversationDetails(inboxPreview, chatId), false);
    assert.equal(hasConversationDetails({ ...inboxPreview, meta: { is_participant: true } }, chatId), true);
    assert.equal(hasConversationDetails({ ...inboxPreview, meta: { is_participant: true } }, 'another-chat'), false);
    assert.equal(hasConversationDetails({ ...inboxPreview, type: 'group', is_group: true }, chatId), false);
});
