import assert from 'node:assert/strict';
import { fileURLToPath } from 'node:url';
import path from 'node:path';
import { createServer } from 'vite';
import vue from '@vitejs/plugin-vue';
import tailwindcss from '@tailwindcss/vite';
import { chromium, webkit } from 'playwright';

const root = fileURLToPath(new URL('../../', import.meta.url));
const server = await createServer({ configFile: false, envFile: false, root, plugins: [vue(), tailwindcss()],
    resolve: { alias: { '@': path.join(root, 'resources/js/spa'), '@D': path.join(root, 'resources/js/spa/apps/desktop'), '@M': path.join(root, 'resources/js/spa/apps/mobile') } },
    server: { host: '127.0.0.1', port: 0, hmr: false } });
await server.listen();
const origin = 'http://127.0.0.1:' + server.httpServer.address().port;
const browser = process.env.MESSENGER_BROWSER === 'webkit' ? await webkit.launch() : await chromium.launch({ channel: process.env.CI ? undefined : 'chrome' });
const a = '7ec727ba-ed57-4b9f-a2ce-7822a86597cd', b = '13e61709-7358-4f69-b19d-bbf7b7915461';
const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a3ioAAAAASUVORK5CYII=', 'base64');
try {
    for (const platform of ['desktop', 'mobile']) {
        const context = await browser.newContext({ viewport: { width: 390, height: 844 }, hasTouch: platform === 'mobile', isMobile: platform === 'mobile' });
        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        const requests = [];
        let release, fail = false;
        await page.route('**/api/**', async route => {
            if (route.request().url().endsWith('/messenger/send')) {
                const data = route.request().postDataJSON(); requests.push(data);
                if (data.content === 'Captured A') await new Promise(done => { release = done; });
                if (fail) return route.fulfill({ status: 403, json: { message: 'Synthetic blocked recipient' } });
                return route.fulfill({ json: { data: { id: 100 + requests.length, chat_uuid: data.chat_id, user_id: 1,
                    content: data.content, type: 'text', has_parent: false, relations: { user: { id: 1, name: 'Uploader' }, reactions: [], media: [] },
                    meta: { is_deleted: false, client_uid: data.client_uid }, date: { iso: new Date().toISOString(), generic: 'Today' } } } });
            }
            return route.fulfill({ json: { data: route.request().url().endsWith('/capabilities')
                ? { enabled: true, user_id: 1, kinds: ['chat'], privacy_options: ['all'] } : [] } });
        });
        await page.goto(origin + '/tests/browser/media-publications.html?kind=chat&platform=' + platform);
        await page.waitForFunction(() => window.publicationTest?.vm);
        const input = page.locator('textarea.chat-composer-field');
        await input.fill('Captured A');
        const sendButton = page.getByRole('button', { name: 'Send message', exact: true });
        if (platform === 'mobile') await sendButton.tap();
        else await sendButton.click();
        if (platform === 'mobile') {
            assert.equal(await input.evaluate(element => document.activeElement === element), true,
                'tapping Send keeps the composer focused for the next message');
        }
        await page.waitForFunction(() => window.publicationTest.store.chatMessages.some(message => message.meta?.local_outgoing?.stage === 'sending'));
        if (platform === 'mobile') {
            assert.equal(await input.evaluate(element => document.activeElement === element), true,
                'composer stays focused while the send request is pending');
        }
        await page.waitForFunction(() => document.querySelector('textarea')?.value === '');
        for (let n = 0; n < 100 && !release; n++) await new Promise(done => setTimeout(done, 10));
        assert.equal(requests[0].chat_id, a);
        assert.equal(requests[0].expected_actor_id, 1);
        await page.evaluate(b => window.publicationTest.store.resetChatState(b), b);
        await input.fill('Draft B');
        release();
        await page.waitForTimeout(350);
        assert.equal(await input.inputValue(), 'Draft B', platform + ' late A acknowledgement keeps B input');
        assert.equal(await page.evaluate(() => window.publicationTest.store.chatMessages.some(message => message.chat_uuid !== window.publicationTest.store.chatId)), false);
        await page.evaluate(a => window.publicationTest.store.resetChatState(a), a);
        await page.waitForTimeout(100);
        assert.equal(await input.inputValue(), '');
        await page.evaluate(b => window.publicationTest.store.resetChatState(b), b);
        await page.waitForFunction(() => document.querySelector('textarea')?.value === 'Draft B');

        fail = true;
        await input.fill('Permanent failure');
        if (platform === 'mobile') await input.evaluate(element => element.blur());
        if (platform === 'mobile') await sendButton.tap();
        else await sendButton.click();
        if (platform === 'mobile') {
            assert.equal(await input.evaluate(element => document.activeElement === element), false,
                'sending after the user dismisses the keyboard does not refocus the composer');
        }
        await page.waitForFunction(() => window.publicationTest.store.chatMessages.some(message => message.meta?.local_outgoing?.stage === 'failed'));
        const uid = await page.evaluate(() => window.publicationTest.store.chatMessages.find(message => message.meta?.local_outgoing?.stage === 'failed').meta.client_uid);
        fail = false;
        await page.evaluate(uid => window.publicationTest.store.retryPendingTextMessage(uid), uid);
        assert.equal(requests.at(-1).client_uid, uid);
        assert.equal(requests.at(-1).chat_id, b);

        await context.setOffline(true);
        await input.fill('Retained offline');
        if (platform === 'mobile') await sendButton.tap();
        else await sendButton.click();
        await page.waitForFunction(() => window.publicationTest.store.chatMessages.some(message => message.content === 'Retained offline' && message.meta?.local_outgoing?.stage === 'queued'));
        await page.waitForFunction(() => document.querySelector('textarea.chat-composer-field')?.value === '');
        if (platform === 'mobile') {
            assert.equal(await input.evaluate(element => document.activeElement === element), true,
                'composer remains focused after the sent draft clears');
        }
        await context.setOffline(false);
        // Explicit flush also covers app resume when no window online event is delivered.
        await page.evaluate(() => window.publicationTest.store.flushPendingTextMessages());
        assert.equal(requests.at(-1).content, 'Retained offline');

        const imageInput = page.locator('input[type=file][accept="image/jpeg,image/png,image/webp"]');
        await imageInput.setInputFiles(Array.from({ length: 10 }, (_, n) => ({ name: 'photo-' + n + '.png', mimeType: 'image/png', buffer: png })));
        await page.waitForFunction(() => window.publicationTest.vm.selectedPublicationMedia.length === 10);
        await input.fill('Caption on first attachment');
        await page.getByRole('button', { name: 'Send message', exact: true }).click();
        await page.waitForFunction(() => window.publicationTest.rows.value.length === 10);
        const media = await page.evaluate(() => window.publicationTest.rows.value.map(row => row.descriptor));
        assert.equal(new Set(media.map(row => row.client_uid)).size, 10);
        assert.equal(media.filter(row => row.content === 'Caption on first attachment').length, 1);
        assert.equal(media.every(row => row.chat_id === b), true);
        await page.evaluate(origin => window.publicationTest.showMedia(origin + '/original.webm', 'video'), origin);
        await page.getByRole('button', { name: 'Open video preview' }).click();
        await page.getByRole('textbox', { name: 'Reply to this media' }).fill('Keep my reply');
        await page.evaluate(async origin => {
            const { colibriEventBus } = await import('/resources/js/spa/kernel/events/bus/index.js');
            colibriEventBus.emit('messenger-media:updated', { id: 42, chat_uuid: window.publicationTest.store.chatId,
                type: 'video', relations: { media: { id: 43, source_url: origin + '/original.webm', playback_url: '/compatible.mp4' } } });
        }, origin);
        // Both fixture URLs deliberately have no media body. A decode error may
        // replace the video with its error view before this assertion runs.
        await page.waitForFunction(() => {
            const app = [...document.querySelectorAll('*')].find(element => element.__vue_app__).__vue_app__;
            return app.config.globalProperties.$pinia._s.get('chat_media_viewer_store').viewerData?.media.sourceUrl === '/compatible.mp4';
        });
        assert.equal(await page.getByRole('textbox', { name: 'Reply to this media' }).inputValue(), 'Keep my reply');
        assert.equal(await page.locator('.chat-media-viewer__download').getAttribute('href'), origin + '/original.webm');
        await page.keyboard.press('Escape');
        assert.deepEqual(errors, [], platform + ' has no runtime errors');
        console.log(platform + ': recipient/actor isolation, drafts, permanent retry, offline recovery and 10 independent attachments passed');
        await context.close();
    }
    const page = await browser.newPage({ viewport: { width: 390, height: 844 } });
    await page.goto(origin + '/tests/browser/messenger-virtual-history.html');
    await page.waitForFunction(() => window.virtualMessengerTest);
    assert.ok(await page.locator('[data-chat-message-id]').count() <= 120);
    await page.evaluate(() => window.virtualMessengerTest.reveal(9000));
    await page.waitForSelector('[data-chat-message-id="9000"]');
    assert.ok(await page.locator('[data-chat-message-id]').count() <= 120);
    await page.evaluate(() => window.virtualMessengerTest.reveal(10000));
    await page.waitForSelector('[data-chat-message-id="10000"]');
    assert.ok(await page.locator('[data-chat-message-id]').count() <= 120);
    console.log('10,000 variable-height messages: DOM bound and offscreen navigation passed');
    await page.route('**/api/**', route => route.fulfill({ json: { data: [], meta: { cursor: 0, has_more: false } } }));
    for (const platform of ['desktop', 'mobile']) {
        await page.goto(origin + '/tests/browser/messenger-thread-render.html?platform=' + platform);
        await page.waitForFunction(() => window.messengerThreadTest);
        await page.waitForTimeout(150);
        assert.deepEqual(await page.evaluate(() => window.messengerThreadTest.errors), [], platform + ' complete thread view renders');
        assert.equal(await page.locator('.test-message').count(), 2);
    }
    console.log('Desktop and mobile complete thread views render without runtime errors');
    await page.evaluate(async () => {
        const { default: Forward } = await import('/resources/js/spa/kernel/vue/components/chat/ForwardMessageDialog.vue');
        const { createApp, h, ref, nextTick } = window.messengerThreadTest.helpers;
        const open = ref(false);
        const target = document.createElement('div'), trigger = document.createElement('button');
        trigger.id = 'forward-focus-return'; trigger.textContent = 'Open forward';
        document.body.append(trigger, target);
        const modal = createApp({ render: () => h(Forward, { isOpen: open.value, onClose: () => { open.value = false; }, chats: [] }) });
        modal.config.globalProperties.$t = key => key;
        modal.mount(target); trigger.focus(); open.value = true;
        await nextTick(); await nextTick();
    });
    await page.waitForFunction(() => document.activeElement?.type === 'search');
    await page.evaluate(() => document.querySelector('[aria-labelledby="forward-message-title"] button:not(:disabled)').focus());
    await page.keyboard.press('Shift+Tab');
    assert.equal(await page.evaluate(() => {
        const buttons = [...document.querySelector('[aria-labelledby="forward-message-title"]').querySelectorAll('button:not(:disabled), input')];
        return document.activeElement === buttons.at(-1);
    }), true);
    await page.keyboard.press('Escape');
    await page.waitForFunction(() => document.activeElement?.id === 'forward-focus-return');
    console.log('Forward dialog: initial focus, keyboard trap, Escape and focus return passed');

    const recorderResult = await page.evaluate(async () => {
        const { useAudioRecorder } = await import('/resources/js/spa/kernel/vue/composables/record/audio-recorder.js');
        const { createApp, h } = window.messengerThreadTest.helpers;
        const originalRecorder = window.MediaRecorder;
        const originalGetUserMedia = navigator.mediaDevices.getUserMedia;
        let stops = 0, stopped = false, recorder;
        navigator.mediaDevices.getUserMedia = async () => ({ getTracks: () => [{ stop: () => { stops++; } }] });
        window.MediaRecorder = class {
            static isTypeSupported() { return true; }
            constructor() { this.state = 'inactive'; }
            start() { this.state = 'recording'; }
            stop() {
                this.state = 'inactive'; stopped = true;
                setTimeout(() => { this.ondataavailable({ data: new Blob(['voice'], { type: 'audio/mp4' }) }); this.onstop(); }, 100);
            }
        };
        const target = document.createElement('div'); document.body.append(target);
        const app = createApp({ setup() { recorder = useAudioRecorder({ maxDuration: 0 }); return () => h('div'); } });
        app.mount(target);
        try {
            const mic = await recorder.startMic();
            if (!mic.ok || !recorder.startRecording()) throw new Error('Synthetic recorder did not start');
            while (!stopped) await new Promise(resolve => setTimeout(resolve, 10));
            const result = await recorder.finalizeRecording();
            app.unmount();
            return { size: result?.blob.size, stops, recording: recorder.isRecording.value };
        } finally {
            window.MediaRecorder = originalRecorder;
            navigator.mediaDevices.getUserMedia = originalGetUserMedia;
            target.remove();
        }
    });
    assert.deepEqual(recorderResult, { size: 5, stops: 1, recording: false });
    console.log('Voice duration boundary: finalize awaits delayed recorder data and releases microphone');

    await page.close();
} finally { await browser.close(); await server.close(); }
