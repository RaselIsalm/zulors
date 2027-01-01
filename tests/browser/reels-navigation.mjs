import assert from 'node:assert/strict';
import { expect } from '@playwright/test';

export async function verifyReelsNavigation(browser, origin, profile, name) {
    const mobile = Boolean(profile.isMobile);
    const context = await browser.newContext(profile);
    const page = await context.newPage();
    const errors = [];
    const documentNavigations = new WeakSet();
    const captureErrors = target => target.on('pageerror', error => {
        // Older WebKit reports canceled fetch promises from the document being
        // unloaded as access-control errors. Only exclude that transport error
        // during an intentional full-document navigation, never app exceptions.
        if (documentNavigations.has(target) && /due to access control checks\.$/.test(error.message)) return;
        errors.push(error.message);
    });
    captureErrors(page);
    const navigateDocument = async (target, url) => {
        documentNavigations.add(target);
        try {
            await target.goto(url);
            await target.waitForLoadState('networkidle');
        } finally {
            documentNavigations.delete(target);
        }
    };
    const entry = target => target.locator(mobile ? '.mobile-safe-navbar button[aria-label="Reels"]' : '#zulors-desktop-app a[aria-label="Reels"]');
    const viewport = mobile ? '.mobile-reels-viewport' : '.reels-desktop-viewport';
    const scroller = mobile ? '.mobile-reels-viewport .snap-y' : '.reels-desktop-viewport .snap-y';
    let release;
    const feedGate = new Promise(resolve => { release = resolve; });
    let entryRequests = 0;
    const firstPageRequests = [];
    await page.route('**/api/timeline/feed?**', async route => {
        const filter = new URL(route.request().url()).searchParams;
        if (filter.get('filter[type]') === 'reels' && !filter.get('filter[cursor]')
            && !filter.get('filter[seed_hash_id]') && Number(filter.get('filter[page]') || 1) === 1) {
            entryRequests++;
            firstPageRequests.push(Object.fromEntries(filter));
            await feedGate;
        }
        await route.continue();
    });

    try {
        await page.goto(`${origin}/__ad-builder/start?entry=reels`);
        await entry(page).waitFor({ state: 'visible', timeout: 25000 });
        const profilePath = await page.locator(mobile ? '.mobile-safe-navbar .grid > div:last-child a' : '#zulors-desktop-app a[href*="/@"]').first().getAttribute('href');
        assert.ok(profilePath?.includes('/@'), 'Own profile destination exists');

        // The first feed response is blocked. Entry must still paint Reels and
        // must not send the viewer through the Posts tab.
        await page.evaluate(() => {
            const original = history.pushState.bind(history);
            window.__primaryNavigationPaths = [];
            history.pushState = (state, unused, url) => {
                window.__primaryNavigationPaths.push(String(url));
                return original(state, unused, url);
            };
        });
        await entry(page).focus();
        await page.keyboard.press('Enter');
        await page.waitForURL(url => url.pathname.startsWith('/explore/reels'));
        await page.locator(viewport).waitFor({ state: 'visible' });
        assert.ok(!(await page.evaluate(() => window.__primaryNavigationPaths)).some(path => path.includes('/explore/posts')));
        release();
        await page.locator(`${scroller} [data-reel-id]`).first().waitFor({ state: 'visible', timeout: 25000 });
        assert.ok(entryRequests <= 1, `Prefetch and entry share one feed request: ${JSON.stringify(firstPageRequests)}`);
        await page.goBack();
        await page.waitForURL(url => url.pathname === '/');
        await page.waitForLoadState('networkidle');

        for (const source of ['/explore/posts', '/explore/people', profilePath]) {
            await navigateDocument(page, new URL(source, origin).href);
            await entry(page).waitFor({ state: 'visible', timeout: 25000 });
            await entry(page).evaluate(element => { element.click(); element.click(); element.click(); });
            await page.waitForURL(url => url.pathname.startsWith('/explore/reels'));
            await page.locator(`${scroller} [data-reel-id]`).first().waitFor({ state: 'visible', timeout: 25000 });
            if (mobile) {
                await expect.poll(() => entry(page).getAttribute('aria-current')).toBe('page');
                await expect.poll(() => page.locator(`${viewport} a[href$="/explore/reels"]`).getAttribute('class')).toMatch(/router-link-active/);
            }
            await page.goBack();
            await page.waitForURL(url => url.pathname === new URL(source, origin).pathname);
            await page.waitForLoadState('networkidle');
        }

        await entry(page).click();
        await page.waitForURL(url => url.pathname.startsWith('/explore/reels'));
        await page.locator(`${scroller} [data-reel-id]`).first().waitFor({ state: 'visible', timeout: 25000 });
        // Scroll the rendered second slide into view. Assigning scrollTop during
        // feed restoration can be reset by a pending layout pass in CI.
        await page.locator(`${scroller} [data-reel-id]`).nth(1).scrollIntoViewIfNeeded();
        await expect.poll(() => page.locator(scroller).evaluate(node => Math.round(node.scrollTop / node.clientHeight))).toBe(1);
        await expect.poll(() => page.locator(scroller).evaluate(node => [...node.querySelectorAll('video')].some(video => video.readyState >= 2 && !video.paused)), { timeout: 20000 }).toBe(true);
        const before = await page.locator(scroller).evaluate(node => {
            const center = node.getBoundingClientRect().top + node.clientHeight / 2;
            const card = [...node.querySelectorAll('[data-reel-id]')].find(card => card.getBoundingClientRect().top <= center && card.getBoundingClientRect().bottom > center);
            window.__reselectedVideo = card.querySelector('video');
            return { id: card.dataset.reelId, top: node.scrollTop, url: location.href, history: history.length };
        });
        const requestsBefore = entryRequests;
        // Desktop Reels cover the sidebar, so exercise its same handler through
        // the DOM; mobile exercises the real visible bottom button.
        await entry(page).evaluate(element => { element.dispatchEvent(new Event('focus')); element.click(); element.click(); });
        const after = await page.locator(scroller).evaluate(node => ({
            id: window.__reselectedVideo.closest('[data-reel-id]').dataset.reelId,
            top: node.scrollTop, url: location.href, history: history.length,
            connected: window.__reselectedVideo.isConnected,
            playing: !window.__reselectedVideo.paused,
        }));
        assert.deepEqual(after, { ...before, connected: true, playing: true }, 'Reselect keeps URL, history, slide and the playing video node');
        assert.equal(entryRequests, requestsBefore, 'Reselect sends no new feed request');

        // A new page has the login cookie but no in-app Back history.
        const direct = await context.newPage();
        captureErrors(direct);
        await direct.goto(`${origin}/explore`);
        await direct.waitForURL(url => url.pathname.startsWith('/explore/reels')).catch(error => {
            throw new Error(`${name}: default Explore entry stayed at ${direct.url()}; errors=${JSON.stringify(errors)}`, { cause: error });
        });
        await direct.locator(viewport).waitFor({ state: 'visible', timeout: 25000 });
        await direct.locator(`${viewport} button[aria-label="Close"]`).first().click();
        await direct.waitForURL(url => url.pathname === '/');
        if (mobile) {
            const native = await context.newPage();
            await native.goto(`${origin}/explore/reels`);
            await native.locator(viewport).waitFor({ state: 'visible', timeout: 25000 });
            assert.equal(await native.evaluate(() => window.ZulorsNativeBack.handle()), true);
            await native.waitForURL(url => url.pathname === '/');
        }
        assert.deepEqual(errors, []);
        console.log(`${name}: direct entry, shared request, tabs/profile, rapid reselect, playback and Back passed.`);
    } finally {
        release();
        await context.close();
    }
}
