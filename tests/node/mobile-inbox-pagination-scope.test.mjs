import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

const storePath = 'resources/js/spa/apps/mobile/store/chats/inbox.store.js';

test('chat history refresh declares and uses older-page merge state inside its fetch action', () => {
	const source = fs.readFileSync(storePath, 'utf8');
	const actionStart = source.indexOf('fetchChatsHistory: async function(options = {}) {');
	const actionEnd = source.indexOf('fetchUnreadCount: function()', actionStart);

	assert.notEqual(actionStart, -1);
	assert.notEqual(actionEnd, -1);

	const actionSource = source.slice(actionStart, actionEnd);
	assert.match(actionSource, /const hadOlderPages = ! append && Boolean\(pagination\.nextCursor\)/);
	assert.match(actionSource, /append \|\| hadOlderPages \? mergeChatItems/);
	assert.match(actionSource, /if\(! hadOlderPages\)/);
});

test('mobile inbox loads mixed chats, restores legacy group caches, and keeps both lists in sync', async () => {
	const direct = { chat_id: 'direct-chat', type: 'direct', unread_messages_count: { raw: 0 } };
	const group = { chat_id: 'group-chat', type: 'group', is_group: true, unread_messages_count: { raw: 2 } };
	const calls = [];
	const storage = new Map([[
		'colibri:mobile:messenger-inbox:v2:viewer-1:chats-history-group',
		JSON.stringify({ timestamp: Date.now(), data: {
			items: [group],
			pagination: { limit: 40, hasMore: false, isLoading: true, isRefreshing: true, requestToken: 9 },
		} }),
	]]);
	const context = {
		defineStore: (_name, definition) => () => Object.assign(definition.state(), definition.actions),
		useAuthStore: () => ({ userData: { id: 1 } }),
		acknowledgeIncomingChatMessage: () => {},
		colibriAPI: () => ({ messenger: () => ({ params: params => ({ getFrom: async endpoint => {
			calls.push([endpoint, params.type]);
			return { data: { data: structuredClone(params.type === 'group' ? [group] : [direct, group]),
				meta: { pagination: { has_more: false } } } };
		} }) }) }),
		window: { addEventListener() {}, localStorage: {
			get length() { return storage.size; },
			key: index => Array.from(storage.keys())[index],
			getItem: key => storage.get(key) ?? null,
			setItem: (key, value) => storage.set(key, value),
			removeItem: key => storage.delete(key),
		} },
	};
	const source = fs.readFileSync(storePath, 'utf8')
		.replace(/^import .*;\r?\n/gm, '')
		.replace('export { useInboxStore };', 'globalThis.makeInboxStore = useInboxStore;');
	vm.runInNewContext(source, context);
	const inbox = context.makeInboxStore();

	assert.equal(inbox.hydrateChatsHistoryCache('group'), true);
	assert.equal(inbox.groupsHistoryPagination.isLoading, false);
	assert.equal(inbox.groupsHistoryPagination.requestToken, 0);
	await inbox.fetchChatsHistory({ force: true, type: 'group' });
	await inbox.fetchChatsHistory({ force: true });
	assert.deepEqual(calls, [['chats', 'group'], ['chats', undefined]]);
	assert.equal(inbox.chatsHistory.length, 2);
	assert.equal(inbox.groupsHistory.length, 1);
	assert.equal(JSON.parse(storage.get('colibri:mobile:messenger-inbox:v2:viewer-1:chats-history-all')).data.pagination.isLoading, undefined);

	inbox.unreadCount = { raw: 2, formatted: 2 };
	inbox.markChatAsRead(group.chat_id);
	assert.equal(inbox.unreadCount.raw, 0);
	assert.equal(inbox.chatsHistory[1].unread_messages_count.raw, 0);
	assert.equal(inbox.groupsHistory[0].unread_messages_count.raw, 0);
	for (const item of [...inbox.chatsHistory, ...inbox.groupsHistory].filter(item => item.chat_id === group.chat_id)) {
		item.last_message_id = 12;
		item.last_message = 'Latest message';
	}
	assert.equal(inbox.markChatMessageAsDeleted(group.chat_id, 11), true);
	assert.equal(inbox.groupsHistory[0].last_message, 'Latest message', 'an older delete keeps the current preview');
	inbox.markChatMessageAsDeleted(group.chat_id, 12);
	assert.equal(inbox.chatsHistory[1].is_deleted, true, 'the current preview is removed without a ReferenceError');
	assert.equal(inbox.groupsHistory[0].last_message, '', 'the group preview is updated too');
	inbox.removeChatFromHistory(group.chat_id);
	assert.equal(inbox.chatsHistory.length, 1);
	assert.equal(inbox.groupsHistory.length, 0);
});
