import assert from 'node:assert/strict';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { createServer } from 'vite';
import vue from '@vitejs/plugin-vue';
import tailwindcss from '@tailwindcss/vite';
import { chromium, webkit } from '@playwright/test';

const root = fileURLToPath(new URL('../../', import.meta.url));
const server = await createServer({
    configFile: false, envFile: false, root,
    plugins: [vue(), tailwindcss()],
    resolve: { alias: {
        '@': path.join(root, 'resources/js/spa'),
        '@M': path.join(root, 'resources/js/spa/apps/mobile'),
        '@D': path.join(root, 'resources/js/spa/apps/desktop'),
    } },
    server: { host: '127.0.0.1', port: 0, hmr: false },
});

await server.listen();
const origin = `http://127.0.0.1:${server.httpServer.address().port}`;
let browser;
try {
    browser = process.env.COMPOSER_WEBKIT === '1'
        ? await webkit.launch()
        : await chromium.launch({ channel: process.env.CI ? undefined : 'chrome' });
    for (const platform of ['mobile', 'desktop']) {
        const page = await browser.newPage({ viewport: { width: platform === 'mobile' ? 390 : 1280, height: 844 } });
        page.setDefaultTimeout(60000);
        page.on('pageerror', error => console.error(error.message));
        await page.addInitScript(() => {
            window.micStops = 0;
            window.micMode = 'ready';
            Object.defineProperty(navigator, 'mediaDevices', { value: { async getUserMedia() {
                if (window.micMode === 'denied') throw new DOMException('Denied', 'NotAllowedError');
                if (window.micMode === 'delayed') await new Promise(resolve => { window.releaseMic = resolve; });
                return { getTracks: () => [{ stop() { window.micStops++; } }] };
            } } });
            window.MediaRecorder = class {
                static isTypeSupported() { return false; }
                state = 'inactive';
                mimeType = 'audio/wav';
                start() { this.state = 'recording'; }
                stop() {
                    this.state = 'inactive';
                    const header = new Uint8Array(44 + 16000);
                    const view = new DataView(header.buffer);
                    header.set(new TextEncoder().encode('RIFF'));
                    view.setUint32(4, header.length - 8, true);
                    header.set(new TextEncoder().encode('WAVEfmt '), 8);
                    view.setUint32(16, 16, true);
                    view.setUint16(20, 1, true);
                    view.setUint16(22, 1, true);
                    view.setUint32(24, 8000, true);
                    view.setUint32(28, 16000, true);
                    view.setUint16(32, 2, true);
                    view.setUint16(34, 16, true);
                    header.set(new TextEncoder().encode('data'), 36);
                    view.setUint32(40, 16000, true);
                    setTimeout(() => {
                        this.ondataavailable({ data: new Blob([header], { type: 'audio/wav' }) });
                        this.onstop();
                    }, 30);
                }
            };
        });
        await page.route('**/api/**', route => route.fulfill({ json: { data: route.request().url().endsWith('/capabilities')
            ? { enabled: true, user_id: 1, kinds: ['chat'], privacy_options: ['all'] } : [] } }));
        await page.goto(`${origin}/tests/browser/media-publications.html?platform=${platform}&kind=chat&thread`, { waitUntil: 'domcontentloaded', timeout: 90000 });
        await page.waitForFunction(() => window.publicationTest);
        await page.addStyleTag({ content: '.chat-composer-shell { position: fixed; inset: auto 0 0; }' });
        const field = page.locator('textarea.chat-composer-field');
        await field.waitFor();
        const measure = () => field.evaluate(element => {
            const box = element.getBoundingClientRect();
            const pill = element.closest('.chat-composer-pill');
            const outer = pill.getBoundingClientRect();
            return {
                height: box.height, scrollHeight: element.scrollHeight,
                overflow: getComputedStyle(element).overflowY,
                fieldWidth: box.width, width: outer.width, left: outer.left, right: outer.right,
                buttons: [...pill.querySelectorAll('button')].filter(button => button.getBoundingClientRect().width > 0).map(button => {
                    const rect = button.getBoundingClientRect();
                    return { width: rect.width, bottom: outer.bottom - rect.bottom,
                        inside: rect.left >= outer.left && rect.right <= outer.right };
                }),
            };
        });
        const checkLayout = async () => {
            const layout = await measure();
            assert.ok(layout.fieldWidth >= 100, `${platform} input remains usable`);
            assert.ok(layout.left >= 0 && layout.right <= page.viewportSize().width, JSON.stringify(layout));
            assert.ok(layout.buttons.every(button => button.inside && button.width > 16 && button.bottom < 12), JSON.stringify(layout));
            return layout;
        };
        assert.equal((await checkLayout()).height, 40, `${platform} empty field is one line`);
        await field.fill('hello');
        await page.waitForTimeout(100);
        assert.equal((await checkLayout()).height, 40);
        await field.fill('first line\nsecond line\nthird line');
        await page.waitForTimeout(100);
        const multiline = await checkLayout();
        assert.ok(multiline.height > 40 && multiline.height < 132, JSON.stringify(multiline));
        await field.fill('Long message\n'.repeat(30));
        await page.waitForTimeout(100);
        assert.equal((await checkLayout()).height, 132);
        assert.equal((await measure()).overflow, 'auto');
        await field.evaluate(element => { element.scrollTop = element.scrollHeight; });
        assert.ok(await field.evaluate(element => element.scrollTop > 0), 'long text scrolls inside the field');
        await field.fill('x'.repeat(1800));
        await page.setViewportSize({ width: 320, height: 400 });
        await page.waitForTimeout(100);
        assert.equal((await checkLayout()).height, 132);
        await field.fill('');
        await page.waitForTimeout(100);
        assert.equal((await checkLayout()).height, 40, 'clearing restores compact height');
        const mic = page.getByRole('button', { name: 'chat.record_voice', exact: true });
        const plus = page.getByRole('button', { name: 'chat.attachment_actions', exact: true });
        await plus.click();
        const menu = page.getByRole('group', { name: 'chat.attachment_actions' });
        assert.deepEqual(await menu.getByRole('button').allTextContents().then(items => items.map(item => item.trim())), [
            'chat.open_camera', 'chat.choose_image', 'chat.choose_audio', 'chat.attachment_video',
            'chat.attachment_file', 'chat.attachment_location',
        ]);
        assert.equal(await menu.locator('svg').count(), 6);
        const menuBounds = await menu.boundingBox();
        assert.ok(menuBounds.x >= 0 && menuBounds.y >= 0 && menuBounds.x + menuBounds.width <= 320);
        await page.keyboard.press('Escape');
        await menu.waitFor({ state: 'detached' });
        await field.fill('Saved draft');
        await page.locator('input[accept^=".pdf"]').setInputFiles({
            name: 'draft.txt', mimeType: 'text/plain', buffer: Buffer.from('Unsent attachment'),
        });
        await page.waitForFunction(() => window.publicationTest.vm.selectedPublicationMedia.length === 1);
        await page.evaluate(() => {
            const { vm } = window.publicationTest;
            vm.repliedMessage = { id: 77, type: 'text', content: 'Original message', date: { time_ago: 'Just now' },
                relations: { user: { name: 'Recipient' }, participant: { color: '#4f46e5' }, media: [] } };
        });
        await mic.click();
        await field.waitFor({ state: 'detached' });
        await page.getByRole('button', { name: 'chat.voice_stop' }).click();
        const audio = page.locator('audio[controls]');
        await audio.waitFor();
        await page.waitForFunction(() => document.querySelector('audio[controls]')?.duration === 1);
        assert.equal(await page.evaluate(() => window.micStops), 1);
        assert.equal(await page.evaluate(() => window.publicationTest.rows.value.length), 0);
        const send = page.getByRole('button', { name: 'chat.voice_send', exact: true });
        await send.evaluate(button => { button.click(); button.click(); });
        await page.waitForFunction(() => document.querySelector('.chat-composer-field, [role="alert"]'));
        assert.equal(await page.getByRole('alert').first().textContent({ timeout: 1000 }).catch(() => null), null);
        await field.waitFor();
        assert.equal(await field.inputValue(), 'Saved draft');
        const rows = await page.evaluate(() => window.publicationTest.rows.value.map(row => row.descriptor));
        assert.equal(rows.length, 1);
        assert.equal(rows[0].content, '');
        assert.equal(rows[0].items[0].mime, 'audio/wav');
        const storedAudio = await page.evaluate(async () => {
            const { db, rows } = window.publicationTest;
            const row = rows.value[0];
            const blob = await db.file(row.key + ':' + row.descriptor.items[0].client_uid);
            return { type: blob?.type, size: blob?.size };
        });
        assert.deepEqual(storedAudio, { type: 'audio/wav', size: 16044 });
        assert.equal(rows[0].parent_id, 77);
        assert.equal(await page.evaluate(() => window.publicationTest.vm.repliedMessage), null);
        assert.equal(await page.evaluate(() => window.publicationTest.vm.selectedPublicationMedia[0]?.name), 'draft.txt');
        assert.equal(rows[0].chat_id, await page.evaluate(() => window.publicationTest.store.chatId));
        await field.fill('');
        await page.evaluate(() => { window.micMode = 'delayed'; });
        await mic.click();
        await page.waitForFunction(() => window.releaseMic);
        await page.evaluate(() => {
            window.publicationTest.store.chatId = 'b0ee923f-2c73-4bf3-8baf-e30bac0fe54c';
            window.releaseMic();
        });
        await field.waitFor();
        await page.waitForFunction(() => window.micStops === 2);
        assert.equal(await audio.count(), 0);
        await page.evaluate(() => { window.micMode = 'denied'; });
        await mic.click();
        await page.waitForFunction(() => window.lastError?.includes('Microphone access'));
        await field.waitFor();
        assert.equal((await checkLayout()).height, 40);
        await page.evaluate(() => { window.micMode = 'ready'; });
        await mic.click();
        await page.getByRole('button', { name: 'chat.voice_stop' }).waitFor();
        await page.evaluate(() => {
            const now = Date.now.bind(Date);
            Date.now = () => now() + 120000;
            window.restoreClock = () => { Date.now = now; };
        });
        await audio.waitFor();
        await page.evaluate(() => window.restoreClock());
        assert.equal(await page.evaluate(() => window.publicationTest.rows.value.length), 1, 'duration limit stops without sending');
        await page.getByRole('button', { name: 'chat.voice_cancel' }).click();
        await field.waitFor();
        assert.equal(await audio.count(), 0);

        await page.evaluate(() => {
            const makeMessage = (id, content, parent = null) => ({
                id, user_id: 1, type: 'text', content,
                has_parent: Boolean(parent), date: { iso: '2026-01-01T13:10:00Z' },
                meta: { is_deleted: false, permissions: {} },
                relations: { user: { id: 1, name: 'Uploader' }, parent, reactions: [], media: [], participant: { color: '#4f46e5' } },
            });
            window.publicationTest.store.chatData = {
                is_group: true,
                relations: { participants: [{ last_read_message_id: 1, last_delivered_message_id: 2 }, { last_read_message_id: 1, last_delivered_message_id: 2 }] },
            };
            window.publicationTest.showThread([
                makeMessage(1, 'OK'),
                makeMessage(2, 'বাংলা লেখা\n\nhttps://example.com/' + 'long-url-'.repeat(80)),
                makeMessage(3, 'Reply', { content: 'Quoted text '.repeat(100), user: { name: 'Sender' } }),
            ]);
        });
        const bubbles = page.locator('.chat-bubble');
        await bubbles.nth(2).waitFor();
        for (const width of [320, 390, 768, 1280]) {
            await page.setViewportSize({ width, height: 844 });
            await page.locator('html').evaluate((element, theme) => { element.dataset.theme = theme; }, width === 390 ? 'dark' : 'light');
            const layout = await bubbles.first().evaluate(element => {
                const text = element.querySelector('.chat-bubble-text > span');
                const time = element.querySelector('time');
                return { width: element.offsetWidth, height: element.offsetHeight, timeTop: time.getBoundingClientRect().top,
                    textTop: text.getBoundingClientRect().top, overflow: document.documentElement.scrollWidth > innerWidth };
            });
            assert.ok(layout.width < 150 && layout.height <= 38 && Math.abs(layout.timeTop - layout.textTop) < 10, JSON.stringify(layout));
            assert.equal(layout.overflow, false);
        }
        assert.equal(await bubbles.nth(0).getByRole('img', { name: 'chat.status_seen' }).count(), 1);
        assert.equal(await bubbles.nth(1).getByRole('img', { name: 'chat.status_delivered' }).count(), 1);
        assert.equal(await bubbles.nth(2).getByRole('img', { name: 'chat.status_sent' }).count(), 1);
        await page.setViewportSize({ width: 320, height: 844 });
        const message = page.getByTestId('chat-message').first();
        const action = message.getByTestId('message-actions-dropdown');
        const beforeActions = await bubbles.first().boundingBox();
        if (platform === 'mobile') await bubbles.first().click();
        else await bubbles.first().hover();
        await action.click();
        assert.equal(await action.getAttribute('aria-expanded'), 'true');
        assert.deepEqual(await bubbles.first().boundingBox(), beforeActions, 'opening a menu does not move the bubble');
        await page.keyboard.press('Escape');
        await message.locator('[data-testid="message-actions-dropdown"][aria-expanded="false"]').waitFor();
        await page.locator('html').evaluate(element => { element.style.fontSize = '125%'; });
        assert.ok(await bubbles.nth(1).locator('a').evaluate(link =>
            link.getBoundingClientRect().right <= window.innerWidth && document.documentElement.scrollWidth <= window.innerWidth));
        assert.equal(await page.evaluate(() => window.fixtureError), undefined);
        console.log(`${platform}: responsive composer and bubble, attachment menu, voice preview, draft isolation, and mic cleanup passed`);
        await page.close();
    }
} finally {
    await browser?.close();
    await server.close();
}
