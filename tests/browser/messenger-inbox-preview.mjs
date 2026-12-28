import assert from 'node:assert/strict';
import { fileURLToPath } from 'node:url';
import path from 'node:path';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { createServer } from 'vite';
import vue from '@vitejs/plugin-vue';

const root = fileURLToPath(new URL('../../', import.meta.url));
const scratch = await mkdtemp(path.join(tmpdir(), 'zulors-messenger-preview-'));
const server = await createServer({
    configFile: false,
    root,
    cacheDir: path.join(scratch, 'vite-cache'),
    plugins: [vue()],
    resolve: { alias: {
        '@': path.join(root, 'resources/js/spa'),
        '@D': path.join(root, 'resources/js/spa/apps/desktop'),
        '@M': path.join(root, 'resources/js/spa/apps/mobile'),
    } },
    server: { host: '127.0.0.1', port: 0, hmr: false },
});
let browser;
try {
    await server.listen();
    const { chromium } = await import('playwright');
    browser = await chromium.launch({ channel: process.env.CI ? undefined : 'chrome', headless: true });
    const page = await browser.newPage();
    await page.goto(`http://127.0.0.1:${server.httpServer.address().port}/tests/browser/messenger-inbox-preview.html`);
    await page.waitForFunction(() => Boolean(window.messengerPreviewTest));

    const chatId = 'aa19c92b-7002-4214-b0ad-c024260bf187';
    const direct = await page.evaluate(chatId => window.messengerPreviewTest.show({
        chat_id: chatId, type: 'direct', is_group: false,
        chat_info: { id: 1, name: 'Friend', avatar_url: '/avatar.png' },
    }), chatId);
    assert.deepEqual(direct.errors, [], 'direct inbox preview does not crash on missing profile username');
    assert.doesNotMatch(direct.html, /href="\/profile\//, 'profile link waits for a valid username');

    const directDetails = await page.evaluate(chatId => window.messengerPreviewTest.show({
        chat_id: chatId, type: 'direct', is_group: false, meta: { is_participant: true },
        chat_info: { id: 1, name: 'Friend', username: 'friend', avatar_url: '/avatar.png' },
    }), chatId);
    assert.deepEqual(directDetails.errors, [], 'complete direct conversation renders');
    assert.match(directDetails.html, /href="\/profile\/friend"/, 'profile link appears when the detailed endpoint supplies username');
    await page.locator('.h-16 .cursor-pointer').first().click();
    assert.deepEqual(await page.evaluate(() => window.messengerPreviewTest.currentRoute()),
        { name: 'messenger_chat_info', chat_id: chatId }, 'desktop profile click opens this chat information');
    assert.deepEqual(await page.evaluate(() => window.messengerPreviewTest.errors), [], 'desktop profile click does not crash');
    await page.locator('#mobile-app .cursor-pointer').first().click();
    assert.deepEqual(await page.evaluate(() => window.messengerPreviewTest.currentRoute()),
        { name: 'messenger_chat_info', chat_id: chatId }, 'mobile profile click opens this chat information');
    assert.deepEqual(await page.evaluate(() => window.messengerPreviewTest.errors), [], 'mobile profile click does not crash');

    const group = await page.evaluate(chatId => window.messengerPreviewTest.show({
        chat_id: chatId, type: 'group', is_group: true,
        chat_info: { id: 2, name: 'Group', avatar_url: '/avatar.png' },
    }), chatId);
    assert.deepEqual(group.errors, [], 'group inbox preview does not crash on missing participant count');

    const groupDetails = await page.evaluate(chatId => window.messengerPreviewTest.show({
        chat_id: chatId, type: 'group', is_group: true, meta: { is_participant: true },
        chat_info: { id: 2, name: 'Group', avatar_url: '/avatar.png', participants_count: { formatted: '3' } },
    }), chatId);
    assert.deepEqual(groupDetails.errors, [], 'complete group conversation renders');

    await page.goto(`http://127.0.0.1:${server.httpServer.address().port}/tests/browser/messenger-thread-render.html`);
    await page.waitForFunction(() => Boolean(window.messengerThreadTest));
    await page.locator('.test-message').nth(1).waitFor();
    assert.deepEqual(await page.evaluate(() => window.messengerThreadTest.errors), [], 'second desktop message renders without a ReferenceError');
    console.log('Messenger desktop inbox previews render without errors');
} finally {
    await browser?.close();
    await server.close();
    await rm(scratch, { recursive: true, force: true });
}
