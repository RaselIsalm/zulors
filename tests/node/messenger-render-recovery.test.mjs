import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';

import { compileTemplate, parse } from '@vue/compiler-sfc';

const compileSfc = (filename) => {
	const source = fs.readFileSync(filename, 'utf8');
	const { descriptor, errors } = parse(source, { filename });

	assert.deepEqual(errors, [], `${filename} should parse`);

	const template = compileTemplate({
		source: descriptor.template.content,
		filename,
		id: filename.replace(/[^a-z0-9]/gi, '-'),
	});

	assert.deepEqual(template.errors, [], `${filename} template should compile`);

	return { descriptor, template };
};

test('mobile and desktop Messenger layouts catch child render errors and show recovery actions', () => {
	const layoutPaths = [
		'resources/js/spa/apps/mobile/layouts/MessengerLayout.vue',
		'resources/js/spa/apps/desktop/layouts/ApplicationMessengerLayout.vue',
	];

	for(const filename of layoutPaths) {
		const { descriptor, template } = compileSfc(filename);

		assert.match(descriptor.script.content, /onErrorCaptured\(/, `${filename} should guard child render errors`);
		assert.match(template.code, /MessengerRenderError/, `${filename} should render the shared recovery view`);
		assert.match(template.code, /retryMessengerView/, `${filename} should expose retry`);
		assert.match(template.code, /returnToInbox/, `${filename} should expose back to inbox`);
	}
});

test('desktop Messenger retry clears the active conversation cache before remounting', () => {
	const filename = 'resources/js/spa/apps/desktop/layouts/ApplicationMessengerLayout.vue';
	const source = fs.readFileSync(filename, 'utf8');

	assert.match(source, /chatStore\.clearChatCache\(route\.params\.chat_id\)/);
	assert.match(source, /chatStore\.resetChatState\(route\.params\.chat_id\)/);
});

test('Messenger search opens safely and keeps request failures inside the search panel', () => {
	const historyPaths = [
		'resources/js/spa/apps/desktop/views/messenger/history/parts/ChatsHistory.vue',
		'resources/js/spa/apps/mobile/views/messenger/children/inbox/parts/ChatsHistory.vue',
	];

	for(const filename of historyPaths) {
		const { descriptor, template } = compileSfc(filename);
		const source = descriptor.script.content;

		assert.match(source, /import\s*\{[^}]*nextTick[^}]*\}\s*from 'vue'/, `${filename} imports nextTick before opening search`);
		assert.match(source, /await nextTick\(\)/, `${filename} focuses search after the panel has rendered`);
		assert.match(source, /inboxStore\.searchMessenger\(currentSearchQuery\)[\s\S]*?catch\(error\)[\s\S]*?state\.searchError/, `${filename} handles search request failures without throwing`);
		assert.match(template.code, /state\.searchError/, `${filename} renders a search error inside the sidebar`);
	}
});

test('Messenger profile clicks use a defined story ref and route to the conversation ID', () => {
	for(const variant of ['desktop', 'mobile']) {
		const filename = `resources/js/spa/apps/${variant}/views/messenger/children/chat/parts/ChatHeader.vue`;
		const { descriptor } = compileSfc(filename);
		const source = descriptor.script.content;
		assert.match(source, /const participantStory = computed\(/, `${variant} profile click has a scoped story ref`);
		assert.match(source, /participantStory: participantStory/, `${variant} template uses the same story ref`);
		assert.match(source, /if\(participantStory\.value\)/, `${variant} profile click can inspect the story ref`);
		assert.match(source, /name: 'messenger_chat_info'[\s\S]*?chat_id: (?:props\.)?chatData(?:\.value)?\.chat_id/, `${variant} info opens with a chat UUID`);

		const infoPage = `resources/js/spa/apps/${variant}/views/messenger/children/chat/ChatInfoPage.vue`;
		assert.match(compileSfc(infoPage).descriptor.script.content,
			/hasConversationDetails\(chatStore\.chatData, route\.params\.chat_id\)/,
			`${variant} info fetches the full record when only an inbox preview is available`);
	}
});

test('shared Messenger recovery view compiles with an alert and both actions', () => {
	const { descriptor, template } = compileSfc('resources/js/spa/kernel/vue/components/chat/MessengerRenderError.vue');

	assert.match(template.code, /role:\s*"alert"/);
	assert.match(template.code, /\$emit\('retry'\)/);
	assert.match(template.code, /\$emit\('back'\)/);
	assert.match(descriptor.script.content, /emits:\s*\['retry', 'back'\]/);
});
