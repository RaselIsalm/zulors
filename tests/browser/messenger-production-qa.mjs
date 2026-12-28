import assert from 'node:assert/strict';
import { readFile, writeFile } from 'node:fs/promises';
import { chromium } from 'playwright';
import { randomUUID } from 'node:crypto';

// This runner only mutates the explicitly created, private Messenger QA fixture.
assert.equal(process.env.MESSENGER_PRODUCTION_QA, '1', 'Explicit production QA flag required.');
const origin = 'https://zulors.com';
const fixture = JSON.parse(await readFile(process.env.MESSENGER_QA_FIXTURE, 'utf8'));
for (const role of ['sender', 'recipient', 'outsider']) {
    assert.ok(fixture.accounts[role]?.username.startsWith('messenger-qa-'));
    assert.ok(fixture.accounts[role]?.password);
}
const { source, destination, group } = fixture.chats;
assert.equal(new Set([source, destination, group]).size, 3);
const allowedChats = new Set([source, destination, group]);
const results = { started_at: new Date().toISOString(), checks: [], api: [], runtime_errors: [], http_500: [], timings: [] };
const resultFile = process.env.MESSENGER_QA_RESULT || '/tmp/zulors-messenger-production-browser-result.json';
const browser = await chromium.launch({ channel: process.env.CI ? undefined : 'chrome',
    args: ['--use-fake-ui-for-media-stream', '--use-fake-device-for-media-stream', '--autoplay-policy=no-user-gesture-required'] });
const pages = {}, contexts = [];
const tag = 'Messenger QA ' + Date.now();
const pause = ms => new Promise(resolve => setTimeout(resolve, ms));
const poll = async (fn, label, timeout = 30000) => {
    const end = Date.now() + timeout;
    while (Date.now() < end) { const value = await fn(); if (value) return value; await pause(750); }
    throw new Error('Timed out: ' + label);
};
function check(name) { results.checks.push({ name, status: 'passed' }); console.log('PASS: ' + name); }
async function api(role, path, method = 'GET', data) {
    assert.ok(path.startsWith('/api/messenger/') || path === '/api/relations/block/user');
    const started = Date.now();
    const response = await pages[role].evaluate(async ({ path, method, data }) => {
        const xsrf = document.cookie.split('; ').find(value => value.startsWith('XSRF-TOKEN='));
        const token = xsrf ? decodeURIComponent(xsrf.slice('XSRF-TOKEN='.length)) : '';
        const response = await fetch(path, { method, credentials: 'include',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': token },
            ...(data ? { body: JSON.stringify(data) } : {}) });
        let body = null;
        try { body = await response.json(); } catch {}
        return { status: response.status, body, retryAfter: Number(response.headers.get('retry-after') || 0) };
    }, { path, method, data });
    results.api.push({ role, path: path.replace(/[a-f0-9-]{36}/g, ':uuid').replace(/\/\d+(?=\/|$)/g, '/:id'),
        method, status: response.status, ms: Date.now() - started });
    return response;
}
async function send(role, chat, content, extra = {}) {
    assert.ok(allowedChats.has(chat));
    const response = await api(role, '/api/messenger/send', 'POST', { chat_id: chat, content,
        client_uid: randomUUID(), expected_actor_id: fixture.accounts[role].id, ...extra });
    assert.equal(response.status, 200, 'QA send must succeed');
    assert.equal(response.body.data.chat_uuid, chat);
    return response.body.data;
}
async function history(role, chat) {
    assert.ok(allowedChats.has(chat));
    for (let attempt = 0; attempt < 4; attempt++) {
        const response = await api(role, '/api/messenger/chat/' + chat + '/messages');
        if (response.status === 200) return response.body.data;
        if (response.status !== 429 || attempt === 3) assert.equal(response.status, 200);
        await pause(Math.max(1000, response.retryAfter * 1000));
    }
    throw new Error('QA history retry limit reached');
}
async function openChat(role, chat) {
    assert.ok(allowedChats.has(chat));
    await pages[role].goto(origin + '/messenger/c/' + chat, { waitUntil: 'domcontentloaded', timeout: 45000 });
    await pages[role].locator('textarea.chat-composer-field').waitFor({ state: 'visible', timeout: 30000 });
}
async function verifyPlayback(page, type, url) {
    return page.evaluate(async ({ type, url }) => {
        const media = document.createElement(type === 'video' ? 'video' : 'audio');
        media.src = url; media.muted = true; media.playsInline = true;
        document.body.append(media);
        try {
            await Promise.race([
                new Promise((resolve, reject) => {
                    media.addEventListener('error', () => reject(new Error('Browser could not decode the QA ' + type)), { once: true });
                    media.addEventListener('loadeddata', resolve, { once: true });
                    media.load();
                }),
                new Promise((_, reject) => setTimeout(() => reject(new Error('QA media decode timeout')), 15000)),
            ]);
            await media.play();
            await new Promise(resolve => setTimeout(resolve, 400));
            if (!(media.currentTime > 0)) throw new Error('QA playback did not advance');
            return { type, readyState: media.readyState, seconds: media.currentTime, duration: media.duration };
        } finally { media.pause(); media.removeAttribute('src'); media.load(); media.remove(); }
    }, { type, url });
}
async function testLiveComposer(layout, viewport) {
    const page = pages.sender;
    await page.setViewportSize(viewport);
    await page.goto(origin + '/switcher/device/' + layout, { waitUntil: 'domcontentloaded', timeout: 45000 });
    await openChat('sender', source);
    const jumpLatest = page.getByRole('button', { name: /Jump to latest/ });
    for (let attempt = 0; attempt < 3 && await jumpLatest.isVisible().catch(() => false); attempt++) {
        const refreshed = page.waitForResponse(response => response.url().includes('/api/messenger/chat/')
            && response.url().includes('/messages') && response.request().method() === 'GET');
        await jumpLatest.click();
        const response = await refreshed;
        if (response.status() === 429) {
            await pause(Math.max(1000, Number(response.headers()['retry-after'] || 1) * 1000));
            continue;
        }
        assert.equal(response.status(), 200, `Live ${layout} latest-history request must succeed`);
        await jumpLatest.waitFor({ state: 'hidden' });
    }
    assert.equal(await jumpLatest.isVisible().catch(() => false), false, `Live ${layout} must reach the newest message before composing`);
    const editor = page.locator('textarea.chat-composer-field');

    await editor.fill('OK');
    const shortAck = page.waitForResponse(response => response.url().endsWith('/api/messenger/send') && response.request().method() === 'POST');
    await page.getByRole('button', { name: 'Send message', exact: true }).click();
    const shortResponse = await shortAck;
    assert.equal(shortResponse.status(), 200);
    const short = (await shortResponse.json()).data;
    const bubble = page.locator(`[data-chat-message-id="${short.id}"] .chat-bubble`);
    await bubble.waitFor();
    const bounds = await bubble.evaluate(element => ({
        width: element.offsetWidth,
        textTop: element.querySelector('.chat-bubble-text > span').getBoundingClientRect().top,
        timeTop: element.querySelector('time').getBoundingClientRect().top,
    }));
    assert.ok(bounds.width < 150 && Math.abs(bounds.textTop - bounds.timeTop) < 10, JSON.stringify(bounds));
    const row = page.locator(`[data-chat-message-id="${short.id}"]`);
    if (layout === 'mobile') await bubble.click();
    else await bubble.hover();
    const messageActions = row.getByRole('button', { name: 'Message actions', exact: true });
    await messageActions.click();
    assert.equal(await messageActions.getAttribute('aria-expanded'), 'true');
    await page.keyboard.press('Escape');
    await row.locator('[data-testid="message-actions-dropdown"][aria-expanded="false"]').waitFor();
    check(`Live ${layout} compact bubble, time, receipt and message actions`);

    const attachments = page.getByRole('button', { name: 'More attachments', exact: true });
    await attachments.click();
    const menu = page.getByRole('group', { name: 'More attachments' });
    assert.deepEqual((await menu.getByRole('button').allTextContents()).map(label => label.trim()), [
        'Camera', 'Photos', 'Audio file', 'Video', 'File', 'Location',
    ]);
    assert.equal(await menu.locator('svg').count(), 6);
    const menuBounds = await menu.boundingBox();
    assert.ok(menuBounds && menuBounds.x >= 0 && menuBounds.y >= 0 && menuBounds.x + menuBounds.width <= viewport.width);
    await menu.getByRole('button', { name: 'Camera', exact: true }).click();
    const camera = page.getByRole('dialog', { name: 'Camera', exact: true });
    await camera.getByRole('button', { name: 'Take photo', exact: true }).waitFor();
    await camera.getByRole('button', { name: 'Close camera', exact: true }).click();
    check(`Live ${layout} attachment options, icons and camera preview`);

    const draft = tag + ' ' + layout + ' unsent draft';
    await editor.fill(draft);
    await page.locator('input[type=file][accept^=".pdf"]').setInputFiles({
        name: 'qa-draft.txt', mimeType: 'text/plain', buffer: Buffer.from('Isolated QA attachment'),
    });
    await page.locator('.publication-selection .publication-preview').waitFor();

    const lastId = Math.max(0, ...(await history('recipient', source)).map(message => Number(message.id)));
    const mic = page.getByRole('button', { name: 'Record voice', exact: true });
    const stop = page.getByRole('button', { name: 'Stop', exact: true });
    const preview = page.getByLabel('Voice recording preview', { exact: true });
    await mic.click();
    await stop.waitFor();
    await pause(950);
    await stop.click();
    await preview.waitFor();
    const previewUrl = await preview.getAttribute('src');
    assert.ok(previewUrl?.startsWith('blob:'));
    await verifyPlayback(page, 'audio', previewUrl);
    await page.getByRole('button', { name: 'Cancel', exact: true }).click();
    await editor.waitFor();
    assert.equal(await editor.inputValue(), draft);
    assert.equal((await history('recipient', source)).some(message => Number(message.id) > lastId && message.type === 'audio'), false);

    await mic.click();
    await stop.waitFor();
    await pause(1250);
    await stop.click();
    const sendVoice = page.getByRole('button', { name: 'Send voice', exact: true });
    await sendVoice.evaluate(button => { button.click(); button.click(); });
    await editor.waitFor();
    assert.equal(await editor.inputValue(), draft);
    assert.equal(await page.locator('.publication-selection .publication-preview').count(), 1);
    const voice = await poll(async () => {
        const messages = (await history('recipient', source)).filter(message => Number(message.id) > lastId && message.type === 'audio');
        assert.ok(messages.length <= 1, 'QA voice Send persisted more than one message');
        return messages.find(message => message.relations.media?.playback_url);
    }, `real ${layout} voice playback and delivery`, 120000);
    assert.ok(!voice.content);
    (results.playback ||= []).push(await verifyPlayback(pages.recipient, 'audio', voice.relations.media.playback_url));
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 1), false);
    await editor.fill('');
    await page.getByRole('button', { name: 'Remove media', exact: true }).click();
    await page.locator('.publication-selection .publication-preview').waitFor({ state: 'detached' });
    check(`Live ${layout} voice record, preview, cancel and single delivery with draft preserved`);
}
async function testCall() {
            await openChat('recipient', source);
            results.websocket = await Promise.all(['sender', 'recipient'].map(async role => ({ role, ...await pages[role].evaluate(() => ({
                state: window.ColibriBRState, runtime: { ...window.__zulorsRealtime?.reverb, app_key: '[public-key-omitted]' },
                channels: Object.entries(window.ColibriBRD?.connector?.pusher?.channels?.channels || {}).map(([name, channel]) => ({ name, subscribed: channel.subscribed }))
            })) })));
            const started = await api('sender', '/api/messenger/calls/start', 'POST', { chat_id: source, media_type: 'audio' });
            assert.equal(started.status, 200);
            const callId = started.body.data.call.call_uuid;
            try {
                await pages.sender.goto(origin + '/messenger/c/' + source + '?call=' + callId);
                await pages.recipient.getByRole('button', { name: 'Answer', exact: true }).click();
                await poll(async () => {
                    const call = await api('sender', '/api/messenger/calls/' + callId);
                    return call.body?.data?.call?.status === 'connected';
                }, 'browser call connection with synthetic microphones', 45000);
                check('QA call answered and connected in two Chromium contexts with synthetic microphones');
            } finally {
                assert.equal((await api('sender', '/api/messenger/calls/' + callId + '/end', 'POST', { reason: 'user_ended' })).status, 200);
            }
            check('QA call ended and resources released');
}
try {
    for (const role of ['sender', 'recipient', 'outsider']) {
        const context = await browser.newContext({ viewport: { width: 1440, height: 1000 }, permissions: ['microphone', 'camera'] });
        contexts.push(context);
        const page = await context.newPage(); pages[role] = page;
        page.on('pageerror', error => results.runtime_errors.push({ role, message: error.message, stack: error.stack }));
        await page.addInitScript(() => {
            const play = HTMLMediaElement.prototype.play;
            HTMLMediaElement.prototype.play = function(...args) {
                const started = new Error('Playback initiated').stack;
                return play.apply(this, args)?.catch(error => {
                    error.stack += '\n' + started;
                    throw error;
                });
            };
        });
        page.on('websocket', socket => socket.on('framereceived', frame => {
            try {
                const event = JSON.parse(String(frame.payload));
                if (['chat.changed', 'pusher_internal:subscription_succeeded'].includes(event.event)) {
                    (results.realtime_frames ||= []).push({ role, event: event.event, at: Date.now() });
                }
            } catch {}
        }));
        page.on('console', message => {
            if (message.type() === 'error' && !message.text().startsWith('Failed to load resource:')) {
                (results.console_errors ||= []).push({ role, message: message.text() });
            }
        });
        page.on('response', response => {
            if (response.status() >= 500 && response.url().startsWith(origin + '/api/')) {
                results.http_500.push({ role, status: response.status(), path: new URL(response.url()).pathname.replace(/[a-f0-9-]{36}/g, ':uuid') });
            }
        });
        page.setDefaultTimeout(30000);
        await page.goto(origin + '/auth/login');
        await page.locator('input[name="authCreds.login"]').fill(fixture.accounts[role].username);
        await page.locator('form button[type="submit"]').click();
        await page.locator('input[name="authCreds.password"]').fill(fixture.accounts[role].password);
        await page.locator('form button[type="submit"]').click();
        await page.waitForURL(url => !url.pathname.includes('/auth/login'));
        await page.goto(origin + '/switch-language/en');
    }
    check('Three dedicated QA accounts signed in through the real login page');
    if (process.env.MESSENGER_QA_PHASE === 'login') {
        results.status = 'login_passed';
    } else if (process.env.MESSENGER_QA_PHASE === 'calls') {
        await openChat('sender', source);
        await testCall();
        results.status = 'calls_passed';
    } else if (process.env.MESSENGER_QA_PHASE === 'composer') {
        const target = await api('sender', '/api/messenger/chat/' + source);
        assert.equal(target.status, 200);
        assert.equal(target.body.data.chat_info.id, fixture.accounts.recipient.id);
        await openChat('recipient', source);
        if (process.env.MESSENGER_QA_LAYOUT !== 'mobile') await testLiveComposer('desktop', { width: 1440, height: 1000 });
        if (process.env.MESSENGER_QA_LAYOUT !== 'desktop') await testLiveComposer('mobile', { width: 320, height: 720 });
        assert.deepEqual(results.http_500, []);
        assert.deepEqual(results.runtime_errors, []);
        results.status = 'composer_passed';
    } else if (['diagnose-media', 'diagnose-media-fast'].includes(process.env.MESSENGER_QA_PHASE)) {
        await openChat('sender', source);
        await pages.sender.evaluate(() => {
            const container = [...document.querySelectorAll('*')].find(element => element.__vue_app__);
            const stores = container?.__vue_app__.config.globalProperties.$pinia?._s;
            window.__qaScopes = [];
            for (const name of ['chats_chat', 'auth_store']) {
                const store = stores?.get(name);
                let last = JSON.stringify([store?.chatId, store?.user?.id, store?.cacheViewerId]);
                store?.$subscribe((mutation, state) => {
                    const current = JSON.stringify([state.chatId, state.user?.id, state.cacheViewerId]);
                    if (current !== last) window.__qaScopes.push({ name, before: last, after: current, at: performance.now() });
                    last = current;
                }, { detached: true, flush: 'sync' });
            }
        });
        const snapshot = () => pages.sender.evaluate(async () => {
            const manifest = await (await fetch('/build/manifest.json')).json();
            const chunk = Object.values(manifest).find(row => row.file?.startsWith('assets/publications-') && row.file.endsWith('.js'));
            const exports = await import('/build/' + chunk.file);
            const manager = Object.values(exports).find(value => value && typeof value.setAccount === 'function');
            const container = [...document.querySelectorAll('*')].find(element => element.__vue_app__);
            const pinia = container?.__vue_app__.config.globalProperties.$pinia;
            return { account: manager.account, capability: manager.capability, epoch: manager.epoch,
                rows: manager.rows.map(row => ({ status: row.status, error: row.error })),
                chat_id: pinia?._s.get('chats_chat')?.chatId, selected: document.querySelectorAll('.publication-preview').length,
                scope_changes: window.__qaScopes,
                tail: document.body.innerText.slice(-1600) };
        });
        results.media_probe = process.env.MESSENGER_QA_PHASE === 'diagnose-media-fast' ? [] : [await snapshot()];
        await pages.sender.locator('input[type=file][accept="image/jpeg,image/png,image/webp"]').setInputFiles(process.env.MESSENGER_QA_MEDIA_DIR + '/zulors-messenger-qa-image.png');
        await pause(500); results.media_probe.push(await snapshot());
        await pause(2500); results.media_probe.push(await snapshot());
        await pages.sender.locator('input[type=file][accept="image/jpeg,image/png,image/webp"]').setInputFiles(process.env.MESSENGER_QA_MEDIA_DIR + '/zulors-messenger-qa-image.png');
        await pause(1000); results.media_probe.push(await snapshot());
        results.status = 'diagnostic_complete';
    } else {
        const target = await api('sender', '/api/messenger/chat/' + source);
        assert.equal(target.status, 200);
        assert.equal(target.body.data.chat_info.id, fixture.accounts.recipient.id);
        const other = await api('sender', '/api/messenger/chat/' + destination);
        assert.equal(other.body.data.chat_info.id, fixture.accounts.outsider.id);
        check('QA conversation identities verified');

        await send('sender', destination, tag + ' destination seed');
        await openChat('recipient', source);
        await openChat('sender', source);
        const editor = pages.sender.locator('textarea.chat-composer-field');
        const content = tag + ' বাংলা text';
        results.first_send_connection = await pages.recipient.evaluate(() => ({ at: Date.now(), state: window.ColibriBRState,
            channels: Object.values(window.ColibriBRD?.connector?.pusher?.channels?.channels || {}).map(channel => ({ subscribed: channel.subscribed })) }));
        await editor.fill(content);
        await pages.recipient.evaluate(text => {
            const observer = new MutationObserver(() => {
                if ([...document.querySelectorAll('[data-testid="chat-message"]')].some(row => row.textContent.includes(text))) {
                    window.__qaTextVisibleAt = Date.now(); observer.disconnect();
                }
            });
            observer.observe(document.body, { childList: true, subtree: true, characterData: true });
        }, content);
        await pages.sender.evaluate(() => {
            const click = event => {
                if (!event.target.closest('button[aria-label="Send message"]')) return;
                document.removeEventListener('click', click, true);
                window.__qaSendClickedAt = Date.now();
                const sample = () => {
                    if (document.querySelector('textarea.chat-composer-field')?.value === '') window.__qaComposerClearedAt = Date.now();
                    else requestAnimationFrame(sample);
                };
                requestAnimationFrame(sample);
            };
            document.addEventListener('click', click, true);
        });
        const ack = pages.sender.waitForResponse(response => response.url().endsWith('/api/messenger/send') && response.request().method() === 'POST');
        const started = Date.now();
        await pages.sender.getByRole('button', { name: 'Send message', exact: true }).click();
        await editor.waitFor({ state: 'visible' });
        await poll(async () => (await editor.inputValue()) === '', 'composer unlock');
        const unlockMs = Date.now() - started;
        const response = await ack;
        if (response.status() !== 200) results.failed_send = { request: response.request().postDataJSON(), response: await response.json() };
        assert.equal(response.status(), 200);
        const sent = (await response.json()).data;
        await pages.recipient.getByTestId('chat-message').filter({ hasText: content }).waitFor();
        const clicked = await pages.sender.evaluate(() => window.__qaSendClickedAt);
        const cleared = await pages.sender.evaluate(() => window.__qaComposerClearedAt);
        const visible = await pages.recipient.evaluate(() => window.__qaTextVisibleAt);
        results.timings.push({ check: 'text_ui', composer_unlock_ms: cleared - clicked, receiver_visible_ms: visible - clicked,
            automation_wait_for_unlock_ms: unlockMs, automation_wait_for_receiver_ms: Date.now() - started });
        await pages.sender.getByTestId('chat-message').filter({ hasText: content }).waitFor();
        assert.equal(await pages.sender.getByTestId('chat-message').filter({ hasText: content }).count(), 1);
        check('Real text send, composer unlock and second-account realtime delivery');

        const mismatch = await api('sender', '/api/messenger/send', 'POST', { chat_id: source, content: tag + ' denied actor',
            client_uid: randomUUID(), expected_actor_id: fixture.accounts.recipient.id });
        assert.equal(mismatch.status, 409);
        const uid = randomUUID();
        const first = await send('sender', source, tag + ' idempotent', { client_uid: uid });
        const second = await send('sender', source, tag + ' idempotent', { client_uid: uid });
        assert.equal(first.id, second.id);
        await pages.recipient.bringToFront();
        await poll(async () => {
            const details = await api('recipient', '/api/messenger/chat/' + source);
            return Number(details.body?.data?.meta?.read_cursor || 0) >= sent.id;
        }, 'focused visible message read acknowledgement');
        const newerRead = await api('recipient', '/api/messenger/chat/' + source + '/read', 'POST', { message_id: first.id });
        const olderRead = await api('recipient', '/api/messenger/chat/' + source + '/read', 'POST', { message_id: sent.id });
        assert.equal(newerRead.status, 200);
        assert.equal(olderRead.status, 200);
        assert.ok(olderRead.body.data.last_read_message_id >= first.id);
        check('Visible read acknowledgement and monotonic cursor on the live database');
        const denied = await api('outsider', '/api/messenger/chat/message/add-reaction', 'POST', { message_id: sent.id, unified_id: '1f44d' });
        assert.equal(denied.status, 404);
        assert.equal((await api('outsider', '/api/messenger/chat/' + source + '/messages')).status, 404);
        check('Actor mismatch, idempotency and outsider access/reaction denial');

        const reply = await send('recipient', source, tag + ' reply', { parent_id: sent.id });
        assert.equal(reply.relations.parent.id, sent.id);
        assert.equal((await api('recipient', '/api/messenger/chat/message/add-reaction', 'POST', { message_id: sent.id, unified_id: '1f44d' })).status, 200);
        const forwarded = await api('sender', '/api/messenger/chat/message/' + sent.id + '/forward', 'POST',
            { destination_chat_id: destination, client_uid: randomUUID(), expected_actor_id: fixture.accounts.sender.id });
        assert.equal(forwarded.status, 200);
        assert.equal(forwarded.body.data.chat_uuid, destination);
        assert.equal(forwarded.body.data.content, content);
        check('Reply, authorized reaction and forwarding to the dedicated destination');

        assert.equal((await api('recipient', '/api/messenger/chat/message/delete', 'DELETE', { message_id: first.id })).status, 200);
        assert.equal((await history('recipient', source)).some(message => message.id === first.id), false);
        assert.equal((await history('sender', source)).some(message => message.id === first.id), true);
        const deleted = await send('sender', source, tag + ' global delete');
        assert.equal((await api('sender', '/api/messenger/chat/message/delete', 'DELETE', { message_id: deleted.id, payload: { delete_for_all: true } })).status, 200);
        const deletedRow = (await history('recipient', source)).find(message => message.id === deleted.id);
        assert.ok(!deletedRow || deletedRow.meta.is_deleted);
        check('Delete for me remains local and global delete reaches the recipient');

        assert.equal((await api('recipient', '/api/relations/block/user', 'POST', { blocked_id: fixture.accounts.sender.id })).status, 200);
        try {
            const blocked = await api('sender', '/api/messenger/send', 'POST', { chat_id: source, content: tag + ' blocked',
                client_uid: randomUUID(), expected_actor_id: fixture.accounts.sender.id });
            assert.equal(blocked.status, 403);
        } finally {
            assert.equal((await api('recipient', '/api/relations/block/user', 'POST', { blocked_id: fixture.accounts.sender.id })).status, 200);
        }
        check('Live block prevents sending; QA relationship restored');

        await openChat('sender', source);
        await editor.fill(tag + ' draft A');
        await pages.sender.locator('a[href="/messenger/c/' + destination + '"]').first().click();
        await editor.fill(tag + ' draft B');
        await pages.sender.locator('a[href="/messenger/c/' + source + '"]').first().click();
        await poll(async () => (await editor.inputValue()) === tag + ' draft A', 'per-chat draft restoration');
        await editor.fill('');
        check('Actual SPA clicks preserve separate conversation drafts');

        const offlineText = tag + ' offline source only';
        const cancelText = tag + ' canceled offline';
        await pages.sender.context().setOffline(true);
        try {
            await editor.fill(offlineText);
            await pages.sender.getByRole('button', { name: 'Send message', exact: true }).click();
            await poll(async () => (await editor.inputValue()) === '', 'offline durable enqueue');
            await editor.fill(cancelText);
            await pages.sender.getByRole('button', { name: 'Send message', exact: true }).click();
            const pending = pages.sender.getByTestId('chat-message').filter({ hasText: cancelText });
            await pending.getByRole('button', { name: 'Cancel pending', exact: true }).click();
            await poll(async () => await pending.count() === 0, 'offline pending cancellation');
            await pages.sender.locator('a[href="/messenger/c/' + destination + '"]').first().click();
        } finally { await pages.sender.context().setOffline(false); }
        await pages.recipient.getByTestId('chat-message').filter({ hasText: offlineText }).waitFor();
        assert.equal((await history('sender', destination)).some(message => message.content === offlineText || message.content === cancelText), false);
        assert.equal((await history('recipient', source)).some(message => message.content === cancelText), false);
        await openChat('sender', source);
        check('Live offline enqueue/cancel and chat switching recover into the original recipient only');

        if (process.env.MESSENGER_QA_MEDIA_DIR) {
            for (const [type, name, accept] of [
                ['image', 'zulors-messenger-qa-image.png', 'image/jpeg,image/png,image/webp'],
                ['video', 'zulors-messenger-qa-video.webm', 'video/'],
                ['audio', 'zulors-messenger-qa-audio.ogg', 'audio/mpeg,audio/mp4,audio/aac,audio/ogg,audio/webm,audio/wav,.m4a'],
            ]) {
                await editor.fill(tag + ' ' + type);
                const input = pages.sender.locator('input[type="file"][accept^="' + accept + '"]');
                await input.setInputFiles(process.env.MESSENGER_QA_MEDIA_DIR + '/' + name);
                await pages.sender.locator('.publication-selection .publication-preview').waitFor({ state: 'visible', timeout: 15000 });
                await pages.sender.getByRole('button', { name: 'Send message', exact: true }).click();
                const row = await poll(async () => (await history('recipient', source)).find(message => message.type === type && message.content === tag + ' ' + type),
                    'real ' + type + ' upload and delivery', 120000);
                assert.ok(row.relations.media.source_url);
                if (type !== 'image') {
                    const ready = await poll(async () => (await history('recipient', source)).find(message => message.id === row.id && message.relations.media.playback_url),
                        type + ' compatible playback completion', 120000);
                    assert.ok(ready.relations.media.playback_url);
                    if (type === 'audio') assert.ok(ready.relations.media.metadata.duration_seconds > 0);
                    (results.playback ||= []).push(await verifyPlayback(pages.recipient, type, ready.relations.media.playback_url));
                } else {
                    await pages.recipient.evaluate(async url => {
                        const image = new Image(); image.src = url; await image.decode();
                        if (!image.naturalWidth) throw new Error('QA image did not decode');
                    }, row.relations.media.source_url);
                }
                check('Real ' + type + ' upload and recipient delivery' + (type === 'image' ? '' : ' with compatible playback'));
            }
        }
        if (process.env.MESSENGER_QA_BATCH === '1') {
            const prior = new Set((await history('recipient', source)).map(row => row.id));
            await editor.fill(tag + ' batch caption');
            await pages.sender.locator('input[type=file][accept="image/jpeg,image/png,image/webp"]').setInputFiles(
                Array.from({ length: 10 }, () => process.env.MESSENGER_QA_MEDIA_DIR + '/zulors-messenger-qa-image.png'));
            await poll(async () => await pages.sender.locator('.publication-preview').count() === 10, 'ten live attachment previews');
            await pages.sender.getByRole('button', { name: 'Send message', exact: true }).click();
            const rows = await poll(async () => {
                const images = (await history('recipient', source)).filter(row => !prior.has(row.id) && row.type === 'image');
                return images.length === 10 ? images : null;
            }, 'ten independent live image deliveries', 120000);
            assert.equal(new Set(rows.map(row => row.id)).size, 10);
            assert.equal(rows.filter(row => row.content === tag + ' batch caption').length, 1);
            check('Ten live attachments arrive as independent messages with the caption on the first only');
        }

        await testLiveComposer('desktop', { width: 1440, height: 1000 });
        await testLiveComposer('mobile', { width: 320, height: 720 });

        await pages.sender.setViewportSize({ width: 390, height: 844 });
        await pages.sender.goto(origin + '/switcher/device/mobile');
        await openChat('sender', source);
        const mobileText = tag + ' mobile';
        await pages.sender.locator('textarea.chat-composer-field').fill(mobileText);
        await pages.sender.getByRole('button', { name: 'Send message', exact: true }).click();
        await pages.recipient.getByTestId('chat-message').filter({ hasText: mobileText }).waitFor();
        assert.equal(await pages.sender.evaluate(() => document.documentElement.scrollWidth > innerWidth + 1), false);
        await pages.sender.screenshot({ path: '/tmp/zulors-messenger-qa-mobile.png' });
        check('Live mobile layout and real mobile send without horizontal overflow');

        const parent = await send('recipient', group, tag + ' retained group parent');
        const groupReply = await send('sender', group, tag + ' retained group reply', { parent_id: parent.id });
        assert.equal((await api('recipient', '/api/messenger/groups/leave', 'POST', { chat_id: group })).status, 200);
        const retained = await history('sender', group);
        assert.ok(retained.some(message => message.id === parent.id));
        assert.equal(retained.find(message => message.id === groupReply.id).relations.parent.id, parent.id);
        assert.equal((await api('recipient', '/api/messenger/chat/' + group + '/messages')).status, 404);
        assert.equal((await api('sender', '/api/messenger/groups/invite/send', 'POST', { chat_id: group, ids: [fixture.accounts.recipient.id] })).status, 200);
        assert.equal((await api('recipient', '/api/messenger/groups/invite/accept', 'POST', { chat_id: group })).status, 200);
        check('Live group leave preserves both messages and replies; QA membership restored through invite');
        if (process.env.MESSENGER_QA_CALL === '1') await testCall();
        assert.deepEqual(results.http_500, []);
        assert.deepEqual(results.runtime_errors, []);
        results.status = 'passed';
    }
} catch (error) {
    results.diagnostics = [];
    for (const [role, page] of Object.entries(pages)) {
        if ([...allowedChats].some(chat => page.url().startsWith(origin + '/messenger/c/' + chat))) {
            results.diagnostics.push({ role, url: page.url(), text: await page.locator('body').innerText({ timeout: 3000 }).then(text => text.slice(0, 2400)).catch(() => '[Page unavailable]'),
                textarea_count: await page.locator('textarea').count().catch(() => 0),
                websocket: await page.evaluate(() => ({ state: window.ColibriBRState, channels: Object.entries(window.ColibriBRD?.connector?.pusher?.channels?.channels || {}).map(([name, channel]) => ({ name, subscribed: channel.subscribed })),
                    calls: (() => { const store = [...document.querySelectorAll('*')].find(element => element.__vue_app__)?.__vue_app__.config.globalProperties.$pinia?._s.get('desktop_call_store'); return store ? { status: store.status, direction: store.direction, visible: store.isVisible, activeChannel: store.activeChannel, error: store.error, mediaProvider: store.mediaProvider } : null; })() })).catch(() => ({ diagnostic_error: 'Page unavailable' })),
                publication_state: await page.evaluate(async () => {
                    const manifest = await (await fetch('/build/manifest.json')).json();
                    const chunk = Object.values(manifest).find(row => row.file?.startsWith('assets/publications-') && row.file.endsWith('.js'));
                    const exports = await import('/build/' + chunk.file);
                    const manager = Object.values(exports).find(value => value && typeof value.setAccount === 'function');
                    return { account: manager?.account, capability: manager?.capability, epoch: manager?.epoch,
                        rows: manager?.rows?.map(row => ({ status: row.status, error: row.error })),
                        selected: document.querySelectorAll('.publication-preview').length,
                        input: document.querySelector('textarea.chat-composer-field')?.value };
                }).catch(error => ({ diagnostic_error: error.message })) });
            await page.screenshot({ path: '/tmp/zulors-messenger-qa-failure-' + role + '.png' }).catch(() => {});
        }
    }
    let message = error.stack || String(error);
    for (const account of Object.values(fixture.accounts)) message = message.split(account.password).join('[redacted]');
    results.status = 'failed'; results.error = message;
    console.error(message); process.exitCode = 1;
} finally {
    results.finished_at = new Date().toISOString();
    await writeFile(resultFile, JSON.stringify(results, null, 2) + '\n', { mode: 0o600 });
    await Promise.all(contexts.map(context => context.close()));
    await browser.close();
}
