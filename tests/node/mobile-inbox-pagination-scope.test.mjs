import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';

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
