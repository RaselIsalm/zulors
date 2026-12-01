import test from 'node:test';
import assert from 'node:assert/strict';
import {
	queuePendingTextMessage,
	readPendingTextMessages,
	removePendingTextMessage,
	pendingTextMessagesForChat,
} from '../../resources/js/spa/kernel/services/chat/text-outbox.js';

function createStorage() {
	const values = new Map();
	return {
		getItem(key) { return values.get(key) ?? null; },
		setItem(key, value) { values.set(key, String(value)); },
		removeItem(key) { values.delete(key); },
	};
}

test('pending text messages persist per viewer and retry keeps the same client identity', () => {
	const storage = createStorage();
	const queuedMessage = {
		chat_id: 'chat-a',
		content: 'hello offline',
		parent_id: 17,
		client_uid: 'stable-client-uid',
		queued_at: Date.now(),
	};

	assert.equal(queuePendingTextMessage(42, queuedMessage, storage), true);
	assert.deepEqual(pendingTextMessagesForChat(42, 'chat-a', storage), [queuedMessage]);
	assert.deepEqual(readPendingTextMessages(99, storage), []);
	assert.equal(removePendingTextMessage(42, 'stable-client-uid', storage), true);
	assert.deepEqual(readPendingTextMessages(42, storage), []);
});

test('queueing the same client identity replaces the old payload and storage failure is safe', () => {
	const storage = createStorage();
	queuePendingTextMessage('viewer-a', { chat_id: 'chat-a', content: 'first', client_uid: 'same-id' }, storage);
	queuePendingTextMessage('viewer-a', { chat_id: 'chat-a', content: 'updated', client_uid: 'same-id' }, storage);
	assert.equal(readPendingTextMessages('viewer-a', storage).length, 1);
	assert.equal(readPendingTextMessages('viewer-a', storage)[0].content, 'updated');

	const unavailableStorage = { getItem() { throw new Error('blocked'); }, setItem() { throw new Error('blocked'); } };
	assert.equal(queuePendingTextMessage('viewer-a', { chat_id: 'chat-a', content: 'hello', client_uid: 'uid' }, unavailableStorage), false);
});
