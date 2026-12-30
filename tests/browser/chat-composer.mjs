import assert from 'node:assert/strict';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { readFile } from 'node:fs/promises';
import { createServer } from 'vite';
import vue from '@vitejs/plugin-vue';
import tailwindcss from '@tailwindcss/vite';
import { chromium, webkit } from '@playwright/test';

const root = fileURLToPath(new URL('../../', import.meta.url));
const legacyCss = process.env.COMPOSER_LEGACY_CSS === '1'
    ? path.join(root, 'public/build', JSON.parse(await readFile(path.join(root, 'public/build/legacy-css.json'), 'utf8'))['resources/css/spa/apps/mobile/main.css'])
    : null;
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
        if (legacyCss && platform === 'desktop') continue;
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
        if (legacyCss) {
            await page.addStyleTag({ path: legacyCss });
            await page.locator('html').evaluate(element => element.classList.add('zulors-android-app'));
        }
        await page.addStyleTag({ content: '.chat-composer-shell { position: fixed; inset: auto 0 0; }' });
        const field = page.locator('textarea.chat-composer-field');
        await field.waitFor();
        const measure = () => field.evaluate(element => {
            const box = element.getBoundingClientRect();
            const pill = element.closest('.chat-composer-pill');
            const outer = pill.getBoundingClientRect();
            const shell = element.closest('.chat-composer-shell');
            const shellStyle = getComputedStyle(shell);
            return {
                height: box.height, scrollHeight: element.scrollHeight,
                overflow: getComputedStyle(element).overflowY,
                resize: getComputedStyle(element).resize,
                fieldWidth: box.width, width: outer.width, left: outer.left, right: outer.right,
                shellLeftPadding: parseFloat(shellStyle.paddingLeft),
                shellRightPadding: parseFloat(shellStyle.paddingRight),
                pillHeight: outer.height,
                pillBorder: parseFloat(getComputedStyle(pill).borderTopWidth),
                pillRadius: parseFloat(getComputedStyle(pill).borderTopLeftRadius),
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
            assert.ok(layout.resize === 'none', `${platform} composer has no browser textarea resize grip`);
            const minimumInset = platform === 'mobile' ? 12 : 8;
            assert.ok(layout.shellLeftPadding >= minimumInset && layout.shellRightPadding >= minimumInset,
                `${platform} composer keeps its responsive side inset: ${JSON.stringify(layout)}`);
            assert.ok(layout.pillBorder >= 1 && layout.pillRadius >= layout.pillHeight / 2 - 1, `${platform} composer keeps its bordered pill shape: ${JSON.stringify(layout)}`);
            assert.ok(layout.buttons.every(button => button.inside && button.width > 16 && button.bottom < 12), JSON.stringify(layout));
            return layout;
        };
        assert.equal((await checkLayout()).height, 42, `${platform} empty field is one line`);
        await field.fill('hello');
        await page.waitForTimeout(100);
        assert.equal((await checkLayout()).height, 42);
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
        assert.equal((await checkLayout()).height, 42, 'clearing restores compact height');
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
        assert.equal((await checkLayout()).height, 42);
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
            const makeMessage = (id, content, parent = null, userId = 1) => ({
                id, user_id: userId, type: 'text', content,
                has_parent: Boolean(parent), date: { iso: '2026-01-01T13:10:00Z' },
                meta: { is_deleted: false, permissions: {} },
                relations: { user: { id: userId, name: userId === 1 ? 'Uploader' : 'Sender' }, parent, reactions: [], media: [], participant: { color: '#4f46e5' } },
            });
            window.publicationTest.store.chatData = {
                is_group: true,
                relations: { participants: [{ last_read_message_id: 1, last_delivered_message_id: 2 }, { last_read_message_id: 1, last_delivered_message_id: 2 }] },
            };
            window.publicationTest.showThread([
                makeMessage(1, 'OK'),
                makeMessage(2, 'বাংলা লেখা 👋\n\nhttps://example.com/' + 'long-url-'.repeat(80)),
                makeMessage(3, 'Reply', { content: 'Quoted text '.repeat(100), user: { name: 'Sender' } }),
                makeMessage(4, 'Incoming message', null, 2),
                Object.assign(makeMessage(5, 'Image attachment'), { type: 'image', relations: {
                    ...makeMessage(5, 'Image attachment').relations,
                    media: { id: 50, source_url: 'https://example.com/chat-image.jpg', thumbnail_url: 'https://example.com/chat-image.jpg', metadata: { dimensions: { width: 640, height: 480 } } },
                } }),
                Object.assign(makeMessage(6, 'Video attachment'), { type: 'video', relations: {
                    ...makeMessage(6, 'Video attachment').relations,
                    media: { id: 60, source_url: 'https://example.com/chat-video.mp4', thumbnail_url: 'https://example.com/chat-video.jpg', metadata: { duration_seconds: 4, dimensions: { width: 640, height: 480 } } },
                } }),
            ]);
        });
        const bubbles = page.locator('.chat-bubble');
        await bubbles.nth(2).waitFor();
        // Failed or initially missing avatars must recover when user data arrives.
        const senderAvatar = page.locator('.chat-message-avatar').first();
        const profileImage = senderAvatar.locator('img').nth(1);
        assert.equal(await profileImage.isVisible(), false, `${platform} uses fallback for missing avatar`);
        await page.evaluate(() => {
            const avatar = 'data:image/svg+xml,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="48" height="48"><rect width="48" height="48" fill="purple"/></svg>');
            window.publicationTest.updateThreadUser(4, { avatar_url: avatar });
        });
        await profileImage.waitFor({ state: 'visible' });
        await page.waitForFunction(() => {
            const image = document.querySelector('.chat-message-avatar img:nth-child(2)');
            return image?.complete && image.naturalWidth > 0;
        });
        assert.equal(await senderAvatar.locator('img').first().isVisible(), false, `${platform} hides fallback after avatar changes`);

        for (const width of [320, 390, 768, 1280]) {
            await page.setViewportSize({ width, height: 844 });
            await page.locator('html').evaluate((element, theme) => { element.dataset.theme = theme; }, width === 390 ? 'dark' : 'light');
            const layout = await bubbles.first().evaluate(element => {
                const text = element.querySelector('.chat-bubble-text > span');
                const time = element.querySelector('time');
                const bubble = getComputedStyle(element);
                const textRange = document.createRange();
                textRange.selectNodeContents(text);
                const renderedTextRects = [...textRange.getClientRects()];
                const meta = getComputedStyle(element.querySelector('.chat-message-meta--inline'));
                return { width: element.offsetWidth, height: element.offsetHeight, timeTop: time.getBoundingClientRect().top,
                    textTop: text.getBoundingClientRect().top,
                    radius: parseFloat(bubble.borderTopLeftRadius), border: parseFloat(bubble.borderTopWidth),
                    metaFloat: meta.float, metaMargin: parseFloat(meta.marginInlineStart),
                    timeGap: renderedTextRects.length === 1 ? time.getBoundingClientRect().left - renderedTextRects.at(-1).right : null,
                    overflow: document.documentElement.scrollWidth > innerWidth };
            });
            assert.ok(layout.width < 150 && layout.height <= 42 && Math.abs(layout.timeTop - layout.textTop) < 10, JSON.stringify(layout));
            assert.ok(layout.radius >= 14 && layout.border >= 1, `${platform} message bubble keeps its card shape: ${JSON.stringify(layout)}`);
            assert.equal(layout.metaFloat, 'none', `${platform} timestamp stays in the text flow instead of overlapping short messages`);
            assert.ok(layout.metaMargin >= 8, `${platform} timestamp has clear spacing from message text: ${JSON.stringify(layout)}`);
            if (layout.timeGap !== null) assert.ok(layout.timeGap >= 4, `${platform} timestamp stays spaced from message text: ${JSON.stringify(layout)}`);
            assert.equal(layout.overflow, false);
            const longBubble = await bubbles.nth(1).evaluate(element => {
                const box = element.getBoundingClientRect();
                const content = element.querySelector('.chat-bubble-text');
                return { left: box.left, right: box.right, textWidth: content.scrollWidth,
                    innerWidth: content.clientWidth, screenWidth: window.innerWidth };
            });
            assert.ok(longBubble.left >= 0 && longBubble.right <= width && longBubble.textWidth <= longBubble.innerWidth + 1,
                `${platform} long message wraps inside its bubble: ${JSON.stringify(longBubble)}`);
            const dateBadge = await page.locator('.chat-date-separator__label').evaluate(element => {
                const box = element.getBoundingClientRect();
                const style = getComputedStyle(element);
                return { left: box.left, right: box.right, border: parseFloat(style.borderTopWidth),
                    radius: parseFloat(style.borderTopLeftRadius), padding: parseFloat(style.paddingLeft), height: box.height };
            });
            assert.ok(dateBadge.left >= 0 && dateBadge.right <= width && dateBadge.border >= 1
                && dateBadge.radius >= dateBadge.height / 2 && dateBadge.padding >= 8,
            `${platform} date stays in its rounded badge: ${JSON.stringify(dateBadge)}`);
        }
        const avatarShape = await page.locator('.chat-message-avatar').first().evaluate(element => ({
            width: element.getBoundingClientRect().width,
            height: element.getBoundingClientRect().height,
            radius: getComputedStyle(element).borderTopLeftRadius,
            border: parseFloat(getComputedStyle(element).borderTopWidth),
        }));
        assert.ok(Math.abs(avatarShape.width - avatarShape.height) <= 1 && avatarShape.radius === '50%' && avatarShape.border >= 1,
            `${platform} incoming avatar keeps a round bordered shape: ${JSON.stringify(avatarShape)}`);
        assert.equal(await bubbles.nth(0).getByRole('img', { name: 'chat.status_seen' }).count(), 1);
        assert.equal(await bubbles.nth(1).getByRole('img', { name: 'chat.status_delivered' }).count(), 1);
        assert.equal(await bubbles.nth(2).getByRole('img', { name: 'chat.status_sent' }).count(), 1);
        await page.setViewportSize({ width: 320, height: 844 });
        const message = page.getByTestId('chat-message').first();
        const action = message.getByTestId('message-actions-dropdown');
        const beforeActions = await bubbles.first().boundingBox();
        await bubbles.first().click();
        await page.getByText('dd.copy_text', { exact: true }).waitFor({ state: 'visible' });
        assert.equal(await action.getAttribute('aria-expanded'), 'true');
        assert.deepEqual(await bubbles.first().boundingBox(), beforeActions, 'opening a menu does not move the bubble');
        await page.keyboard.press('Escape');
        await message.locator('[data-testid="message-actions-dropdown"][aria-expanded="false"]').waitFor();

        const incomingBubble = bubbles.nth(3);
        const messageRoot = incomingBubble.locator('xpath=../../..');
        assert.equal(await messageRoot.evaluate(element => getComputedStyle(element).userSelect), 'none', 'message text does not trigger native selection');
        assert.equal(await incomingBubble.locator('.chat-bubble-text').evaluate(element => getComputedStyle(element).userSelect), 'none', 'nested message text does not trigger native selection');
        await incomingBubble.locator('time').click();
        await page.getByText('dd.copy_text', { exact: true }).waitFor({ state: 'visible' });
        await page.keyboard.press('Escape');

        const imageCard = bubbles.nth(4).locator('.chat-media-card');
        const videoCard = bubbles.nth(5).locator('.chat-media-card');
        for (const [index, mediaCard] of [imageCard, videoCard].entries()) {
            await mediaCard.click();
            await page.getByText('dd.copy_text', { exact: true }).waitFor({ state: 'visible' });
            await page.getByText('labels.view', { exact: true }).waitFor({ state: 'visible' });
            if (index === 0) {
                await page.getByText('labels.view', { exact: true }).click();
                const viewer = page.getByRole('dialog', { name: 'Media preview' });
                await viewer.waitFor({ state: 'visible' });
                await viewer.getByRole('button', { name: 'Close preview' }).click();
            } else await page.keyboard.press('Escape');
        }
        if (platform === 'mobile') {
            const longPress = async target => {
                await target.evaluate(element => {
                    const rect = element.getBoundingClientRect();
                    element.dispatchEvent(new PointerEvent('pointerdown', { bubbles: true, pointerId: 7, pointerType: 'touch', isPrimary: true, button: 0, clientX: rect.left + 8, clientY: rect.top + 8 }));
                });
                await page.waitForTimeout(550);
                await target.evaluate(element => {
                    const rect = element.getBoundingClientRect();
                    element.dispatchEvent(new PointerEvent('pointerup', { bubbles: true, pointerId: 7, pointerType: 'touch', isPrimary: true, button: 0, clientX: rect.left + 8, clientY: rect.top + 8 }));
                });
                await page.getByText('dd.copy_text', { exact: true }).waitFor({ state: 'visible' });
                await page.keyboard.press('Escape');
            };
            await longPress(bubbles.first().locator('.chat-bubble-text'));
            await longPress(incomingBubble.locator('.chat-bubble-text'));
            await longPress(incomingBubble.locator('time'));
            await longPress(bubbles.nth(1).locator('.chat-bubble-text > span').first());
            await longPress(imageCard);
            await longPress(videoCard);
        } else {
            for (const bubble of [bubbles.first(), incomingBubble]) {
                await bubble.dispatchEvent('contextmenu', { button: 2 });
                await page.getByText('dd.copy_text', { exact: true }).waitFor({ state: 'visible' });
                await page.keyboard.press('Escape');
            }
        }
        await page.locator('html').evaluate(element => { element.style.fontSize = '125%'; });
        assert.ok(await bubbles.nth(1).locator('a').evaluate(link =>
            link.getBoundingClientRect().right <= window.innerWidth && document.documentElement.scrollWidth <= window.innerWidth));
        // Menus stay inside short/zoomed viewports and align with their message.
        for (const size of [{ width: 390, height: 440 }, { width: 320, height: 320 }, { width: 768, height: 600 }]) {
            await page.setViewportSize(size);
            for (const [index, side] of [[0, 'end'], [3, 'start']]) {
                const bubble = bubbles.nth(index);
                await bubble.scrollIntoViewIfNeeded();
                await bubble.locator('time').click();
                const menu = page.getByRole('dialog', { name: 'Message actions', exact: true });
                await menu.waitFor({ state: 'visible' });
                await page.waitForTimeout(200);
                const rect = await menu.boundingBox();
                assert.ok(rect.x >= 11 && rect.y >= 11 && rect.x + rect.width <= size.width - 11 && rect.y + rect.height <= size.height - 11,
                    `${platform} ${side} menu fits short viewport: ${JSON.stringify(rect)}`);
                const bubbleRect = await bubble.boundingBox();
                const desiredLeft = side === 'end' ? bubbleRect.x + bubbleRect.width - rect.width : bubbleRect.x;
                assert.ok(Math.abs(rect.x - Math.max(12, Math.min(desiredLeft, size.width - rect.width - 12))) <= 1,
                    `${platform} menu aligns with the ${side} of the selected bubble`);
                const actions = menu.locator('.message-context-actions');
                const lastAction = actions.locator('button').last();
                await lastAction.scrollIntoViewIfNeeded();
                const actionRect = await lastAction.boundingBox();
                assert.ok(actionRect.y + actionRect.height <= rect.y + rect.height + 1, 'last action remains reachable');
                assert.ok(await actions.evaluate(element => element.clientHeight > 0));
                await page.keyboard.press('Escape');
            }
        }
        await page.setViewportSize({ width: 390, height: 844 });
        await page.evaluate(() => {
            window.reactionCalls = [];
            window.publicationTest.store.addReaction = (reaction, message) => window.reactionCalls.push({ reaction, message });
        });
        for (const index of [0, 3]) {
            await bubbles.nth(index).locator('time').click();
            await page.getByRole('dialog', { name: 'Message actions', exact: true }).getByRole('button', { name: 'Love', exact: true }).click();
            await page.getByRole('dialog', { name: 'Message actions', exact: true }).waitFor({ state: 'hidden' });
        }
        assert.deepEqual(await page.evaluate(() => window.reactionCalls), [
            { reaction: '2764-fe0f', message: 1 }, { reaction: '2764-fe0f', message: 4 },
        ], 'reaction belongs to the selected incoming or outgoing message');
        await incomingBubble.evaluate(element => {
            const selection = window.getSelection();
            const range = document.createRange();
            range.selectNodeContents(element.querySelector('.chat-bubble-text'));
            selection.removeAllRanges();
            selection.addRange(range);
            document.dispatchEvent(new Event('selectionchange'));
        });
        assert.equal(await page.evaluate(() => window.getSelection().toString()), '', 'native message selection is cleared');
        assert.equal(await incomingBubble.evaluate(element => element.dispatchEvent(new Event('selectstart', { bubbles: true, cancelable: true }))), false,
            'message selection is prevented before the native Copy bar');

        assert.equal(await page.evaluate(() => window.fixtureError), undefined);
        console.log(`${platform}: responsive composer, incoming/outgoing message actions, attachment menu, voice preview, draft isolation, and mic cleanup passed`);
        await page.close();
    }
} finally {
    await browser?.close();
    await server.close();
}
