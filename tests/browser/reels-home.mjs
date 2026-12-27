import assert from 'node:assert/strict';
import { spawn, execFileSync } from 'node:child_process';
import { mkdtemp, mkdir, writeFile, rm, copyFile } from 'node:fs/promises';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { chromium, devices, expect, webkit, firefox } from '@playwright/test';
import { verifyResponsiveReels, verifyLongReels } from './reels-responsive.mjs';
import { verifyReelsNavigation } from './reels-navigation.mjs';

const root = path.resolve(import.meta.dirname, '../..');
const scratch = await mkdtemp(path.join(tmpdir(), 'zulors-reels-'));
const port = process.env.REELS_TEST_PORT ? Number(process.env.REELS_TEST_PORT) : await new Promise((resolve, reject) => {
    const listener = createServer();
    listener.once('error', reject);
    listener.listen(0, '127.0.0.1', () => {
        const { port: freePort } = listener.address();
        listener.close((error) => error ? reject(error) : resolve(freePort));
    });
});
const origin = `http://127.0.0.1:${port}`;
const ffmpeg = process.env.REELS_TEST_FFMPEG || 'ffmpeg';
const env = {
    ...process.env,
    APP_ENV: 'testing', APP_KEY: 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
    APP_URL: origin, DB_CONNECTION: 'sqlite', DB_DATABASE: path.join(scratch, 'testing.sqlite'),
    AD_BUILDER_TEST_DIR: scratch, BROADCAST_CONNECTION: 'null', CACHE_STORE: 'file',
    SESSION_DRIVER: 'file', QUEUE_CONNECTION: 'sync', MAIL_MAILER: 'array',
    MAIL_FROM_ADDRESS: 'tests@example.test', BACKUP_EMAIL: 'tests@example.test',
    REELS_BROWSER_FIXTURE: '1',
};

await writeFile(env.DB_DATABASE, '');
execFileSync('php', ['tests/browser/ad-builder-setup.php'], { cwd: root, env });
for(const [shape, size] of [['vertical', '180x320'], ['square', '256x256'], ['landscape', '320x180']]) {
    execFileSync(ffmpeg, [
        '-hide_banner', '-loglevel', 'error', '-f', 'lavfi', '-i', `testsrc2=size=${size}:rate=12`,
        '-t', '4', '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-movflags', '+faststart',
        path.join(scratch, 'public', `${shape}.mp4`),
    ]);
    const hlsDirectory = path.join(scratch, 'public', `${shape}-hls`);
    await mkdir(hlsDirectory);
    execFileSync(ffmpeg, [
        '-hide_banner', '-loglevel', 'error', '-i', path.join(scratch, 'public', `${shape}.mp4`),
        '-f', 'lavfi', '-i', 'sine=frequency=440', '-t', '4', '-c:v', 'libx264', '-pix_fmt', 'yuv420p',
        '-b:v', '180k', '-g', '24', '-sc_threshold', '0', '-c:a', 'aac', '-b:a', '48k',
        '-hls_time', '2', '-hls_playlist_type', 'vod', '-hls_flags', 'independent_segments',
        path.join(hlsDirectory, 'index.m3u8'),
    ]);
}
await writeFile(path.join(scratch, 'public', 'reel-en.vtt'), 'WEBVTT\n\n00:00.000 --> 00:03.000\nTest caption\n');
await copyFile(
    path.join(root, 'resources/js/spa/kernel/services/feed-session/reels-card-window.js'),
    path.join(scratch, 'public', 'reels-card-window.js')
);

const server = spawn('php', ['-S', `127.0.0.1:${port}`, '-t', 'public', 'tests/browser/ad-builder-router.php'], { cwd: root, env });
let serverLog = '';
server.stderr.on('data', (data) => { serverLog = (serverLog + data).slice(-12000); });
let browser;
let releasePage = () => {};
let rejectFirstPage = false;

async function swipe(page, fromY, toY) {
    const cdp = await page.context().newCDPSession(page);
    try {
        await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x: 160, y: fromY }] });
        for(let step = 1; step <= 10; step++) {
            await cdp.send('Input.dispatchTouchEvent', {
                type: 'touchMove', touchPoints: [{ x: 160, y: fromY + (toY - fromY) * step / 10 }],
            });
            await page.waitForTimeout(20);
        }
        await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
    } finally {
        await cdp.detach();
    }
}

async function verifyHlsPlayback(browser, profile, browserName) {
    const page = await browser.newPage(profile);
    const runtimeErrors = [];
    page.on('console', message => {
        if (message.type() === 'error' && /(?:ReferenceError|TypeError):/.test(message.text())) runtimeErrors.push(message.text());
    });
    try {
        const mobile = Boolean(profile.isMobile);
        const selector = mobile ? '#zulors-mobile-app video' : '#zulors-desktop-app video';
        await page.bringToFront();
        await page.goto(`${origin}/__ad-builder/start?entry=reels&hls=1`);
        const home = page.locator(selector).first();
        await home.waitFor({ state: 'visible', timeout: 25000 });
        if (!mobile) {
            await home.scrollIntoViewIfNeeded();
            await home.evaluate(video => { video.muted = true; return video.play(); });
        }
        await expect.poll(() => home.evaluate(video => video.readyState >= 2)).toBe(true);
        await home.click();
        await page.waitForURL('**/explore/reels/**');
        const scroller = page.locator(mobile ? '.mobile-reels-viewport .snap-y' : '.snap-y:has(.reel-desktop-slide)');
        const active = () => page.evaluate(selector => {
            const node = document.querySelector(selector);
            if (!node) return null;
            const midpoint = node.getBoundingClientRect().top + node.clientHeight / 2;
            const card = Array.from(node.querySelectorAll('[data-reel-id]')).find(slide => {
                const bounds = slide.getBoundingClientRect();
                return bounds.top <= midpoint && bounds.bottom > midpoint;
            });
            const video = card?.querySelector('video');
            return video && !video.paused && video.readyState >= 2
                ? { id: card.dataset.reelId, index: Math.round(node.scrollTop / node.clientHeight), adaptive: /^(blob:)|\.m3u8/.test(video.currentSrc) }
                : null;
        }, mobile ? '.mobile-reels-viewport .snap-y' : '.snap-y:has(.reel-desktop-slide)');
        await expect.poll(async () => (await active())?.index, { timeout: 20000 }).toBe(0);
        assert.equal((await active()).adaptive, true);
        const firstId = (await active()).id;
        if (mobile) {
            // WebKit's automation protocol has no native swipe primitive.
            await scroller.evaluate(node => {
                const bounds = node.getBoundingClientRect();
                for (const [type, portion] of [['touchstart', .75], ['touchmove', .5], ['touchend', .25]]) {
                    const touch = { identifier: 1, target: node, clientX: bounds.left + bounds.width / 2, clientY: bounds.top + bounds.height * portion };
                    const event = new Event(type, { bubbles: true, cancelable: true });
                    Object.defineProperties(event, { touches: { value: type === 'touchend' ? [] : [touch] }, changedTouches: { value: [touch] } });
                    node.dispatchEvent(event);
                }
            });
        } else await page.keyboard.press('ArrowDown');
        await expect.poll(async () => (await active())?.index, { timeout: 20000 }).toBe(1);
        const second = await active();
        assert.notEqual(second.id, firstId);
        assert.equal(second.adaptive, true);
        await page.reload({ waitUntil: 'domcontentloaded' });
        await expect.poll(async () => (await active())?.id, { timeout: 20000 }).toBe(second.id);
        assert.equal((await active()).adaptive, true);
        assert.deepEqual(runtimeErrors, []);
        console.log(`${browserName} HLS entry, next Reel and reload passed.`);
    } finally {
        await page.close();
    }
}

try {
    await expect.poll(async () => fetch(origin).then(response => response.ok).catch(() => false)).toBe(true);
    browser = await chromium.launch(process.env.REELS_TEST_USE_BUNDLED_CHROMIUM === '1' ? {} : { channel: 'chrome' });
    for (const [profile, name] of [
        [devices['iPhone 13'], 'Chrome mobile'],
        [{ ...devices['Pixel 5'], userAgent: `${devices['Pixel 5'].userAgent} ZulorsAndroidApp` }, 'Chrome Android app profile'],
        [{ viewport: { width: 1440, height: 900 } }, 'Chrome desktop'],
    ]) {
        if (process.env.REELS_TEST_NAVIGATION_PROFILE && name !== process.env.REELS_TEST_NAVIGATION_PROFILE) continue;
        await verifyReelsNavigation(browser, origin, profile, name);
    }
    if (process.env.REELS_TEST_NAVIGATION_ONLY !== '1') {
    const page = await browser.newPage({
        ...devices['Pixel 5'],
        userAgent: `${devices['Pixel 5'].userAgent} ZulorsAndroidApp`,
    });
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    let entryRequests = 0;
    let entrySeed = '';
    let requestedCompactMode;
    let continuationRequests = 0;
    const entryGate = new Promise(resolve => { releasePage = resolve; });
    await page.route('**/api/timeline/feed?**', async (requestRoute) => {
        const params = new URL(requestRoute.request().url()).searchParams;
        if(params.get('filter[type]') === 'reels' && params.get('filter[cursor]')) continuationRequests++;
        if(params.get('filter[type]') === 'reels' && !params.get('filter[seed_hash_id]') && params.get('filter[refresh_reason]') === 'warm') {
            await requestRoute.fulfill({ status: 200, json: { data: [], meta: { feed: { has_more: false } } } });
            return;
        }
        if(params.get('filter[type]') === 'reels' && params.get('filter[seed_hash_id]') && !params.get('filter[cursor]')) {
            entryRequests++;
            entrySeed = params.get('filter[seed_hash_id]');
            requestedCompactMode = params.get('filter[reels_compact]');
            await entryGate;
            if(rejectFirstPage) {
                await requestRoute.fulfill({ status: 503, json: { message: 'Fixture temporarily unavailable' } });
                return;
            }
        }
        await requestRoute.continue();
    });

    await page.goto(`${origin}/__ad-builder/start?entry=reels`);
    const homeVideo = page.locator('#zulors-mobile-app video').first();
    await expect(homeVideo).toBeVisible({ timeout: 25000 });
    assert.equal(await page.evaluate(() => window.BackendEmbeds?.config?.features?.reels_compact_feed?.enabled), true, 'Fixture enables compact mode');
    await expect.poll(() => homeVideo.evaluate(video => video.readyState >= 2)).toBe(true);
    await homeVideo.evaluate(video => { video.pause(); video.currentTime = 1.5; });
    await expect.poll(() => homeVideo.evaluate(video => !video.seeking && video.currentTime >= 1.4)).toBe(true);
    const wasMuted = await homeVideo.evaluate(video => video.muted);
    await homeVideo.click();
    await page.waitForURL('**/explore/reels/**');
    const scroller = page.locator('.mobile-reels-viewport .snap-y');
    await expect(scroller).toBeVisible();
    await expect.poll(() => entryRequests).toBe(1);
    assert.equal(requestedCompactMode, '1');
    assert.ok(new URL(page.url()).pathname.endsWith('/' + entrySeed), 'The tapped Home post opens first');
    await expect.poll(() => scroller.locator('video').first().evaluate(video => video.readyState >= 2 && !video.paused)).toBe(true);

    const openingReel = await scroller.locator('video').first().evaluate(video => ({ time: video.currentTime, muted: video.muted }));
    assert.ok(openingReel.time >= 1.4, 'The same playback position is restored on the first Reel');
    assert.equal(openingReel.muted, wasMuted);

    const captions = scroller.getByRole('button', { name: 'Closed captions' }).first();
    await captions.click();
    await expect(captions).toHaveAttribute('aria-pressed', 'true');
    await expect.poll(() => scroller.locator('video').first().evaluate(video => video.textTracks[0]?.mode)).toBe('showing');
    await captions.click();
    const currentSlide = () => scroller.evaluate(node => Math.round(node.scrollTop / node.clientHeight));
    assert.equal(await currentSlide(), 0);
    await swipe(page, 585, 125);
    await expect.poll(currentSlide).toBe(1);
    await expect(scroller.locator('[data-reel-tail-slot]')).toBeInViewport();
    await swipe(page, 125, 585);
    await expect.poll(currentSlide).toBe(0);
    await swipe(page, 585, 125);
    await expect.poll(currentSlide).toBe(1);
    releasePage();
    await expect.poll(() => scroller.locator('.reel-mobile-slide').count()).toBeGreaterThan(2);
    await expect.poll(currentSlide).toBe(1);
    await swipe(page, 585, 125);
    await expect.poll(currentSlide).toBe(2);
    await expect.poll(() => scroller.locator('video').evaluateAll(videos => videos.some(video => !video.paused && video.videoWidth > 0))).toBe(true);
    assert.ok(await scroller.locator('video').count() <= 3, 'Only active and adjacent videos are mounted');
    await swipe(page, 125, 585);
    await expect.poll(currentSlide).toBe(1);
    assert.equal(entryRequests, 1, 'Tapping Home starts a single seeded feed request');
    await expect.poll(() => continuationRequests).toBeGreaterThan(0);
    await page.goBack();
    await page.waitForURL(origin + '/');

    await expect(homeVideo).toBeVisible();
    const preparedRequestCount = entryRequests;
    await homeVideo.click();
    await page.waitForURL('**/explore/reels/**');
    await expect.poll(() => scroller.locator('.reel-mobile-slide').count()).toBeGreaterThan(1);
    assert.equal(entryRequests, preparedRequestCount, 'Reopening a prepared session reuses the existing cursor and cards');
    await page.goBack();
    await page.waitForURL(origin + '/');

    await page.evaluate(() => {
        window.BackendEmbeds.config.features.reels_home_handoff.enabled = false;
        window.dispatchEvent(new CustomEvent('zulors:recommendations-invalidated'));
        const nativePlay = HTMLVideoElement.prototype.play;
        let stalledVideo;
        let reentered = false;
        HTMLVideoElement.prototype.play = function() {
            if(! reentered && this.closest('.reel-mobile-slide')) {
                if(! stalledVideo) {
                    stalledVideo = this;
                    Object.defineProperty(this, 'readyState', { configurable: true, value: 1 });
                    return new Promise(() => {});
                }
                if(this === stalledVideo) {
                    reentered = true;
                    delete this.readyState;
                    HTMLVideoElement.prototype.play = nativePlay;
                }
            }
            return nativePlay.call(this);
        };
    });
    rejectFirstPage = true;
    const failedAttemptStart = entryRequests;
    await expect(homeVideo).toBeVisible();
    await homeVideo.click();
    await page.waitForURL('**/explore/reels/**');
    await expect(scroller).toBeVisible();
    await expect.poll(() => scroller.locator('video').first().evaluate(video => !video.paused && video.currentTime > 0.1), { timeout: 12000 }).toBe(true);
    await swipe(page, 585, 125);
    await expect.poll(currentSlide).toBe(1);
    const retry = page.locator('.reel-tail-status').getByRole('button', { name: 'Retry' });
    await expect(retry).toBeVisible();
    await expect.poll(() => entryRequests).toBe(failedAttemptStart + 3);
    await swipe(page, 125, 585);
    await expect.poll(currentSlide).toBe(0);
    await expect.poll(() => scroller.locator('video').first().evaluate(video => !video.paused && video.currentTime > 0.1)).toBe(true);
    await swipe(page, 585, 125);
    await expect.poll(currentSlide).toBe(1);
    await expect(retry).toBeInViewport();
    rejectFirstPage = false;
    await retry.click();
    await expect.poll(() => scroller.locator('.reel-mobile-slide').count()).toBeGreaterThan(1);
    await expect.poll(currentSlide).toBe(1);

    await page.goBack();
    await page.waitForURL(origin + '/');
    await scroller.waitFor({ state: 'detached' });
    await expect(homeVideo).toBeVisible();
    let stalledMedia;
    const mediaRoute = '**/__ad-assets/*.mp4';
    const stallInitialMedia = async route => {
        if(! stalledMedia && new URL(page.url()).pathname.startsWith('/explore/reels/')) {
            stalledMedia = route;
            return;
        }
        await route.continue();
    };
    await page.route(mediaRoute, stallInitialMedia);
    try {
        await homeVideo.click();
        await page.waitForURL('**/explore/reels/**');
        await expect.poll(() => Boolean(stalledMedia)).toBe(true);
        await expect.poll(() => scroller.locator('video').first().evaluate(video => !video.paused && video.currentTime > 0.1), { timeout: 12000 }).toBe(true);
    } finally {
        await stalledMedia?.abort().catch(() => {});
        await page.unroute(mediaRoute, stallInitialMedia);
    }
    await swipe(page, 585, 125);
    await expect.poll(currentSlide).toBe(1);
    await page.setViewportSize({ width: 320, height: 410 });
    await expect.poll(() => scroller.locator('.reel-mobile-actions').nth(1).evaluate(node => getComputedStyle(node).flexDirection)).toBe('row');
    assert.equal(await currentSlide(), 1, 'Resize keeps the selected Reel');

    const desktop = await browser.newPage({ viewport: { width: 1440, height: 855 } });
    desktop.on('pageerror', (error) => errors.push(error.message));
    let desktopSeedRequests = 0;
    const desktopPrepared = desktop.waitForResponse(response => {
        const params = new URL(response.url()).searchParams;
        return params.get('filter[type]') === 'reels' && params.get('filter[seed_hash_id]') && params.get('filter[refresh_reason]') === 'warm' && response.ok();
    });
    desktop.on('request', request => {
        const params = new URL(request.url()).searchParams;
        if(params.get('filter[type]') === 'reels' && params.get('filter[seed_hash_id]') && !params.get('filter[cursor]')) desktopSeedRequests++;
    });
    await desktop.bringToFront();
    await desktop.goto(`${origin}/__ad-builder/start?entry=reels`);
    const desktopVideo = desktop.locator('#zulors-desktop-app video').first();
    await expect(desktopVideo).toBeVisible({ timeout: 25000 });
    // Explicitly play like a user who watches the Home card before opening Reels.
    await desktopVideo.scrollIntoViewIfNeeded();
    await desktopVideo.evaluate(video => { video.muted = true; video.pause(); return video.play(); });
    await (await desktopPrepared).finished();
    const preparedRequests = desktopSeedRequests;
    await desktopVideo.click();
    await desktop.waitForURL('**/explore/reels/**');
    const desktopScroller = desktop.locator('.snap-y').filter({ has: desktop.locator('.reel-desktop-slide') });
    const desktopSlide = () => desktopScroller.evaluate(node => Math.round(node.scrollTop / node.clientHeight));
    await expect.poll(() => desktopScroller.locator('.reel-desktop-slide').count()).toBeGreaterThan(1);
    await expect.poll(() => desktopScroller.locator('video').first().evaluate(video => video.readyState >= 2 && !video.paused)).toBe(true);
    assert.equal(desktopSeedRequests, preparedRequests, 'A fully prepared Home page needs no replacement request');
    await desktop.keyboard.press('ArrowDown');
    await expect.poll(desktopSlide).toBe(1);

    const reloadPage = await browser.newPage({ ...devices['Pixel 5'] });
    reloadPage.on('pageerror', (error) => errors.push(error.message));
    await reloadPage.bringToFront();
    await reloadPage.goto(`${origin}/__ad-builder/start?entry=reels`);
    await reloadPage.locator('#zulors-mobile-app video').first().click();
    await reloadPage.waitForURL('**/explore/reels/**');
    const reloadScroller = reloadPage.locator('.mobile-reels-viewport .snap-y');
    await expect(reloadScroller.locator('[data-reel-id]').nth(4)).toBeAttached();
    await expect(reloadScroller).toBeVisible();
    const reloadViewport = await reloadScroller.boundingBox();
    const metadataOnlyVideo = reloadScroller.locator('[data-reel-id]').nth(1).locator('video');
    await metadataOnlyVideo.evaluate(video => {
        const play = video.play;
        Object.defineProperty(video, 'readyState', { configurable: true, value: 1 });
        video.play = function () {
            delete this.readyState;
            return play.call(this);
        };
    });
    for (let slide = 1; slide <= 4; slide++) {
        await swipe(reloadPage, reloadViewport.y + reloadViewport.height * 0.8, reloadViewport.y + reloadViewport.height * 0.2);
        await expect.poll(() => reloadScroller.evaluate(node => Math.round(node.scrollTop / node.clientHeight))).toBe(slide);
        if (slide === 1) {
            await expect.poll(() => metadataOnlyVideo.evaluate(video => video.readyState >= 2 && !video.paused)).toBe(true);
        }
    }
    const activeReel = () => reloadScroller.locator('[data-reel-id]').evaluateAll(slides => {
        const scroller = slides[0]?.parentElement;
        if (!scroller) return null;
        const middle = scroller.getBoundingClientRect().top + scroller.clientHeight / 2;
        return slides.find(slide => {
            const bounds = slide.getBoundingClientRect();
            return bounds.top <= middle && bounds.bottom > middle;
        })?.dataset.reelId;
    });
    const checkpoint = await activeReel();
    assert.ok(checkpoint, 'The active Reel is known before reload');
    assert.notEqual(checkpoint, new URL(reloadPage.url()).pathname.split('/').at(-1));
    await reloadPage.reload({ waitUntil: 'domcontentloaded' });
    await expect.poll(activeReel).toBe(checkpoint);
    await expect.poll(() => reloadScroller.locator('video').evaluateAll(videos =>
        videos.filter(video => !video.paused && video.readyState >= 2).length)).toBe(1);
    const archivedWindow = await reloadPage.evaluate(async () => {
        const { maintainReelCardWindow } = await import('/__ad-assets/reels-card-window.js');
        const fixture = {
            viewerKey: 'window-fixture', feedSessionId: 'window-fixture',
            posts: Array.from({ length: 180 }, (_, index) => ({
                id: index + 1, hash_id: String(index + 1), type: 'video', content: `Reel ${index + 1}`,
            })),
        };
        const waitFor = async (predicate) => {
            for (let i = 0; i < 50; i++) {
                if (predicate()) return true;
                await new Promise(resolve => setTimeout(resolve, 25));
            }
            return false;
        };
        maintainReelCardWindow(fixture, 150);
        const archived = await waitFor(() => Boolean(fixture.posts[0].archiveKey));
        maintainReelCardWindow(fixture, 0);
        const restored = await waitFor(() => fixture.posts[0].content === 'Reel 1');
        return { archived, restored, count: fixture.posts.length };
    });
    assert.deepEqual(archivedWindow, { archived: true, restored: true, count: 180 });
    await reloadPage.close();
    await desktop.bringToFront();
    await desktop.keyboard.press('ArrowUp');
    await expect.poll(desktopSlide).toBe(0);
    await desktop.keyboard.press('Escape');
    await desktop.waitForURL(origin + '/');
    await desktop.evaluate(() => {
        window.BackendEmbeds.config.features.reels_compact_feed.enabled = false;
        window.BackendEmbeds.config.features.reels_home_handoff.enabled = false;
    });
    const legacyResponse = desktop.waitForResponse(response => {
        const query = new URL(response.url()).searchParams;
        return query.get('filter[type]') === 'reels' && query.get('filter[reels_compact]') === '0';
    });
    await desktopVideo.click();
    await desktop.waitForURL('**/explore/reels/**');
    assert.equal((await (await legacyResponse).json()).meta.feed.reels_compact, undefined);
    await expect.poll(() => desktopScroller.locator('.reel-desktop-slide').count()).toBeGreaterThan(1);
    await desktop.keyboard.press('ArrowDown');
    await expect.poll(desktopSlide).toBe(1);

    assert.deepEqual(errors, []);
    console.log('Passed Home → Reels, delayed and failed entry, one-slide navigation, compact layout, Back and desktop keyboard navigation.');
    if (process.env.REELS_TEST_RESPONSIVE === '1') {
        await verifyResponsiveReels(browser, origin, devices['Pixel 5'], 'Chrome mobile');
        await verifyResponsiveReels(browser, origin, { viewport: { width: 1440, height: 900 } }, 'Chrome desktop');
    }
    if (process.env.REELS_TEST_LONG_SESSION === '1') {
        await verifyLongReels(browser, origin, devices['Pixel 5'], swipe);
    }
    }
    // Use an installed compatible Playwright core on older macOS test hosts.
    const compatibleCore = process.env.REELS_TEST_BROWSER_CORE ? await import(process.env.REELS_TEST_BROWSER_CORE) : null;
    for (const [enabled, launcher, profile, name] of [
        [process.env.REELS_TEST_WEBKIT, compatibleCore?.webkit || webkit, (compatibleCore?.devices || devices)['iPhone 13'], 'WebKit iPhone profile'],
        [process.env.REELS_TEST_FIREFOX, compatibleCore?.firefox || firefox, { viewport: { width: 1440, height: 855 } }, 'Firefox'],
    ]) {
        if (enabled !== '1') continue;
        const testBrowser = await launcher.launch({ timeout: 20000, ...(name.startsWith('WebKit') && process.env.REELS_TEST_WEBKIT_EXECUTABLE ? { executablePath: process.env.REELS_TEST_WEBKIT_EXECUTABLE } : {}) });
        try {
            await verifyReelsNavigation(testBrowser, origin, profile, name);
            if (process.env.REELS_TEST_NAVIGATION_ONLY !== '1') await verifyHlsPlayback(testBrowser, profile, name);
            if (process.env.REELS_TEST_RESPONSIVE === '1') {
                await verifyResponsiveReels(testBrowser, origin, profile, name);
            }
        } finally {
            await testBrowser.close();
        }
    }
} catch(error) {
    console.error(serverLog);
    throw error;
} finally {
    releasePage();
    await browser?.close();
    if(server.exitCode === null && server.signalCode === null) {
        await new Promise(resolve => {
            server.once('exit', resolve);
            server.kill();
        });
    }
    await rm(scratch, { recursive: true, force: true });
}
