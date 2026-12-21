import assert from 'node:assert/strict';
import { expect } from '@playwright/test';

const mobileScroller = '.mobile-reels-viewport .snap-y';
const desktopScroller = '.snap-y:has(.reel-desktop-slide)';

async function inspectReel(page, mobile, safe = {}) {
    return page.evaluate(({ selector, mobile, safe }) => {
        const scroller = document.querySelector(selector);
        if (!scroller) return null;
        const center = scroller.getBoundingClientRect().top + scroller.clientHeight / 2;
        const card = [...scroller.querySelectorAll('[data-reel-id]')].find(node => {
            const bounds = node.getBoundingClientRect();
            return bounds.top <= center && bounds.bottom > center;
        });
        const video = card?.querySelector('video');
        if (!video) return null;

        const actions = card.querySelector(mobile ? '.reel-mobile-actions' : '.reel-actions');
        const caption = card.querySelector(mobile ? '.reel-mobile-caption' : '.reel-info-mobile');
        const media = card.querySelector('.reel-mobile-media-controls');
        const header = mobile ? document.querySelector('.mobile-safe-overlay-top') : null;
        const bounds = element => element?.getBoundingClientRect();
        const outside = (rect, left = 0, right = 0) => rect.width > 0 && rect.height > 0 && (
            rect.left < left - 1 || rect.top < -1 || rect.right > innerWidth - right + 1 || rect.bottom > innerHeight + 1
        );
        const overlap = (first, second) => first && second &&
            Math.min(first.right, second.right) - Math.max(first.left, second.left) > 1 &&
            Math.min(first.bottom, second.bottom) - Math.max(first.top, second.top) > 1;
        const regions = [card, video, actions, caption, media].filter(Boolean);
        const controls = [...card.querySelectorAll('button, .reel-action-button'), ...(header?.querySelectorAll('button') || [])];
        const missed = controls.filter(control => {
            const rect = bounds(control);
            if (!rect.width || !rect.height || getComputedStyle(control).visibility !== 'visible') return false;
            if (outside(rect, safe.left, safe.right)) return true;
            return !control.contains(document.elementFromPoint(rect.x + rect.width / 2, rect.y + rect.height / 2));
        }).map(control => control.getAttribute('aria-label') || control.textContent.trim());
        const videos = [...scroller.querySelectorAll('video')];
        return {
            id: card.dataset.reelId,
            index: Math.round(scroller.scrollTop / scroller.clientHeight),
            ready: video.readyState >= 2 && !video.paused,
            fit: getComputedStyle(video).objectFit,
            sourceRatio: video.videoWidth / video.videoHeight,
            mounted: videos.length,
            playing: videos.filter(node => !node.paused).length,
            missed,
            outside: regions.filter(element => outside(bounds(element))).map(element => element.className),
            overlap: Boolean(overlap(bounds(actions), bounds(caption)) || overlap(bounds(media), bounds(header)) || overlap(bounds(media), bounds(actions))),
            switcher: [...document.querySelectorAll('.zulors-device-switcher')].some(element => element.getClientRects().length > 0),
            horizontalOverflow: document.documentElement.scrollWidth > innerWidth + 1,
        };
    }, { selector: mobile ? mobileScroller : desktopScroller, mobile, safe });
}

async function expectLayout(page, mobile, id, safe = {}) {
    await expect.poll(async () => {
        const state = await inspectReel(page, mobile, safe);
        if (!state) return null;
        const { ready, fit, missed, outside, overlap, switcher, horizontalOverflow } = state;
        return { id: state.id, ready, fit, missed, outside, overlap, switcher, horizontalOverflow };
    }, { timeout: 25000 }).toEqual({
        id, ready: true, fit: 'contain', missed: [], outside: [], overlap: false,
        switcher: false, horizontalOverflow: false,
    });
}

export async function verifyResponsiveReels(browser, origin, profile, name) {
    const mobile = Boolean(profile.isMobile);
    const page = await browser.newPage(profile);
    try {
        await page.bringToFront();
        await page.goto(`${origin}/__ad-builder/start?entry=reels&hls=1`);
        await page.locator(mobile ? '#zulors-mobile-app video' : '#zulors-desktop-app video').first().waitFor({ state: 'visible', timeout: 25000 });
        const posts = await page.evaluate(async () => {
            const response = await fetch(`/api/timeline/feed?filter[type]=reels&filter[session_id]=layout-${Date.now()}`, { headers: { Accept: 'application/json' } });
            return (await response.json()).data.map(post => ({ id: post.hash_id, ratio: post.relations?.media?.[0]?.metadata?.aspect_ratio }));
        });
        const dimensions = mobile
            ? [[320, 568], [360, 640], [390, 844], [430, 932], [768, 1024], [844, 390], [1024, 768], [320, 410], [320, 320]]
            : [[1920, 1080], [1440, 900], [1366, 768], [1024, 768], [900, 600], [768, 1024], [844, 390], [1024, 500], [600, 600]];
        for (const ratio of [9 / 16, 1, 16 / 9]) {
            const target = posts.find(post => Math.abs(post.ratio - ratio) < .02);
            assert.ok(target, `Missing fixture at aspect ratio ${ratio}`);
            await page.setViewportSize(profile.viewport);
            await page.goto(`${origin}/explore/reels/${target.id}`, { waitUntil: 'domcontentloaded' });
            for (const [width, height] of dimensions) {
                await page.setViewportSize({ width, height });
                await expectLayout(page, mobile, target.id);
                assert.ok(Math.abs((await inspectReel(page, mobile)).sourceRatio - ratio) < .02);
            }
        }

        if (mobile) {
            const target = posts.find(post => post.ratio < .85);
            const content = 'দীর্ঘ ভিডিওর বিবরণ পরীক্ষা। '.repeat(80);
            await page.route('**/api/timeline/feed?**', async route => {
                const response = await route.fetch();
                const payload = await response.json();
                for (const post of payload.data || []) {
                    post.content = content;
                    post.relations.reactions = [{ unified_id: 'heart', total: 123456789, has_reacted: false }];
                    for (const key of ['comments_count', 'shares_count', 'bookmarks_count']) {
                        post[key] = { raw: 123456789, formatted: '123,456,789' };
                    }
                }
                await route.fulfill({ response, json: payload });
            });
            await page.goto(`${origin}/explore/reels/${target.id}`, { waitUntil: 'domcontentloaded' });
            await page.setViewportSize({ width: 320, height: 410 });
            await expectLayout(page, true, target.id);
            const card = page.locator(`[data-reel-id="${target.id}"]`);
            await expect.poll(() => card.locator('.reel-action-count').first().textContent()).toBe('123.5M');
            const expand = card.locator('.reel-mobile-caption button[aria-expanded]');
            await expand.click();
            const sheet = page.locator('.reel-caption-sheet');
            const scrollable = sheet.locator('.overflow-y-auto');
            await expect.poll(() => sheet.isVisible()).toBe(true);
            await expect.poll(() => scrollable.evaluate(node => {
                node.scrollTop = node.scrollHeight;
                return node.scrollHeight > node.clientHeight && node.scrollTop > 0;
            })).toBe(true);
            await sheet.getByRole('button', { name: 'Show less' }).click();
            await expect.poll(() => sheet.count()).toBe(0);
            await expectLayout(page, true, target.id);

            for (const [width, height, font, top, left, right] of [
                [390, 844, 16, 59, 0, 0], [844, 390, 16, 0, 47, 47],
                [320, 568, 20, 24, 0, 0], [390, 844, 24, 59, 0, 0],
                [390, 844, 32, 59, 0, 0], [320, 568, 32, 24, 0, 0],
            ]) {
                await page.setViewportSize({ width, height });
                await page.evaluate(({ font, top, left, right }) => {
                    const style = document.documentElement.style;
                    style.fontSize = `${font}px`;
                    style.setProperty('--mobile-safe-top', `${top}px`);
                    style.setProperty('--mobile-safe-left', `${left}px`);
                    style.setProperty('--mobile-safe-right', `${right}px`);
                }, { font, top, left, right });
                await expectLayout(page, true, target.id, { left, right });
            }
        }
        console.log(`${name}: 27 aspect-ratio/viewport cases${mobile ? ', enlarged text, safe areas and scrollable caption' : ''} passed.`);
    } finally {
        await page.close();
    }
}

export async function verifyLongReels(browser, origin, profile, swipe) {
    const page = await browser.newPage(profile);
    try {
        await page.bringToFront();
        await page.goto(`${origin}/__ad-builder/start?entry=reels&hls=1&count=120`);
        await page.locator('#zulors-mobile-app video').first().click({ timeout: 25000 });
        await page.waitForURL('**/explore/reels/**');
        const scroller = page.locator(mobileScroller);
        const ids = [];
        await expect.poll(async () => (await inspectReel(page, true))?.ready, { timeout: 25000 }).toBe(true);
        const viewport = await scroller.boundingBox();
        const start = viewport.y + viewport.height * .72;
        const end = viewport.y + viewport.height * .22;
        ids.push((await inspectReel(page, true)).id);
        for (let index = 1; index <= 100; index++) {
            await swipe(page, start, end);
            await expect.poll(async () => {
                const state = await inspectReel(page, true);
                return state?.ready && state.playing === 1 ? state.index : null;
            }, { timeout: 20000 }).toBe(index);
            const state = await inspectReel(page, true);
            assert.ok(state.mounted <= 3, `Too many mounted videos at slide ${index}`);
            assert.ok(!ids.includes(state.id), `Repeated Reel at slide ${index}`);
            ids.push(state.id);
            if (index % 20 === 0) console.log(`${index} consecutive Reel swipes passed.`);
        }
        await swipe(page, end, start);
        await expect.poll(async () => (await inspectReel(page, true))?.id).toBe(ids[99]);
        await page.reload({ waitUntil: 'domcontentloaded' });
        await expect.poll(async () => {
            const state = await inspectReel(page, true);
            return state?.ready && state.playing === 1 ? state.id : null;
        }, { timeout: 25000 }).toBe(ids[99]);
        console.log('100 forward swipes, unique IDs, three-player limit, backward navigation and reload passed.');
    } finally {
        await page.close();
    }
}
