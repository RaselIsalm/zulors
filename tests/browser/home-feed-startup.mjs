import assert from 'node:assert/strict';
import { spawn, execFileSync } from 'node:child_process';
import { mkdtemp, writeFile, rm } from 'node:fs/promises';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { chromium, devices, expect, webkit } from '@playwright/test';

const root = path.resolve(import.meta.dirname, '../..');
const scratch = await mkdtemp(path.join(tmpdir(), 'zulors-home-feed-'));
const port = await new Promise((resolve, reject) => {
    const listener = createServer();
    listener.once('error', reject);
    listener.listen(0, '127.0.0.1', () => {
        const { port: freePort } = listener.address();
        listener.close(error => error ? reject(error) : resolve(freePort));
    });
});
const origin = `http://127.0.0.1:${port}`;
const env = {
    ...process.env,
    APP_ENV: 'testing', APP_KEY: 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
    APP_URL: origin, DB_CONNECTION: 'sqlite', DB_DATABASE: path.join(scratch, 'testing.sqlite'),
    AD_BUILDER_TEST_DIR: scratch, BROADCAST_CONNECTION: 'null', CACHE_STORE: 'file',
    SESSION_DRIVER: 'file', QUEUE_CONNECTION: 'sync', MAIL_MAILER: 'array',
    MAIL_FROM_ADDRESS: 'tests@example.test', BACKUP_EMAIL: 'tests@example.test',
};

await writeFile(env.DB_DATABASE, '');
execFileSync('php', ['tests/browser/ad-builder-setup.php'], { cwd: root, env });
const server = spawn('php', ['-S', `127.0.0.1:${port}`, '-t', 'public', 'tests/browser/ad-builder-router.php'], { cwd: root, env });
let serverLog = '';
server.stderr.on('data', data => { serverLog = (serverLog + data).slice(-12000); });
let browser;
let safari;

async function verifyStartup(browserType, contextOptions, label) {
    const context = await browserType.newContext(contextOptions);
    const page = await context.newPage();
    const pageErrors = [];
    page.on('pageerror', error => pageErrors.push(error.message));
    const feedResponses = [];
    page.on('response', response => {
        if (new URL(response.url()).pathname === '/api/timeline/feed') {
            feedResponses.push(response.status());
        }
    });

    let firstPageRequests = 0;
    const firstPageUrls = [];
    let holdRefresh = false;
    let releaseRefresh;
    const refreshGate = new Promise(resolve => { releaseRefresh = resolve; });
    let releaseFirstPage;
    let markRequestSeen;
    const requestSeen = new Promise(resolve => { markRequestSeen = resolve; });
    const firstPageGate = new Promise(resolve => { releaseFirstPage = resolve; });

    await page.route('**/api/timeline/feed?**', async route => {
        const params = new URL(route.request().url()).searchParams;
        if((params.get('filter[type]') || params.get('type')) === 'for_you'
            && (params.get('filter[page]') || params.get('page')) === '1') {
            firstPageRequests++;
            firstPageUrls.push(route.request().url());
            markRequestSeen();
            if(firstPageRequests === 1) await firstPageGate;
            if(holdRefresh) await refreshGate;
        }
        await route.continue();
    });

    try {
        await page.goto(`${origin}/__ad-builder/start?entry=home-feed-startup`, { waitUntil: 'domcontentloaded' });
        await Promise.race([
            requestSeen,
            page.waitForTimeout(15000).then(() => { throw new Error(`${label}: first Home feed request did not start`); }),
        ]);

        // Let Home's mounted lifecycle hook register; then trigger the same browser
        // revalidation events that previously replaced the initial request.
        await page.waitForTimeout(2100);
        await page.evaluate(() => {
            window.dispatchEvent(new PageTransitionEvent('pageshow'));
            window.dispatchEvent(new Event('focus'));
            window.dispatchEvent(new Event('online'));
        });
        await page.waitForTimeout(600);
        assert.equal(firstPageRequests, 1, `${label}: startup and lifecycle refresh must share the first-page request (${firstPageUrls.join(' | ')})`);

        releaseFirstPage();
        await expect(page.getByText('Home feed startup fixture 1', { exact: true }).first()).toBeVisible({ timeout: 20000 });
        await page.waitForTimeout(500);
        assert.equal(firstPageRequests, 1, `${label}: no replacement request should run after startup completes`);

        holdRefresh = true;
        await page.reload({ waitUntil: 'domcontentloaded' });
        await expect(page.getByText('Home feed startup fixture 1', { exact: true }).first(),
            `${label}: the actual Home renders its saved post while the refresh response is held`).toBeVisible({ timeout: 15000 });
        assert.deepEqual(pageErrors, [], `${label}: no uncaught browser errors`);
    }
    catch(error) {
        releaseFirstPage();
        throw new Error(`${label}: ${error.message}\nFeed responses: ${feedResponses.join(', ')}\nPage errors: ${pageErrors.join(' | ')}\n${serverLog}`);
    }
    finally {
        releaseRefresh();
        await context.close();
    }
}

async function verifyRetryRecovery(browserType, contextOptions, label) {
    const context = await browserType.newContext(contextOptions);
    const page = await context.newPage();
    let firstPageRequests = 0;
    const firstPageUrls = [];

    await page.route('**/api/timeline/feed?**', async route => {
        const params = new URL(route.request().url()).searchParams;
        if((params.get('filter[type]') || params.get('type')) === 'for_you'
            && (params.get('filter[page]') || params.get('page')) === '1') {
            firstPageRequests++;
            firstPageUrls.push(route.request().url());
            if(firstPageRequests <= 3) {
                await route.fulfill({ status: 503, json: { message: 'Fixture transient feed failure' } });
                return;
            }
        }
        await route.continue();
    });

    try {
        await page.goto(`${origin}/__ad-builder/start?entry=home-feed-startup`, { waitUntil: 'domcontentloaded' });
        const retry = page.getByRole('button', { name: 'Retry' });
        await expect(retry, `${label}: Retry appears after automatic attempts are exhausted`).toBeVisible({ timeout: 20000 });
        await page.evaluate(() => {
            window.dispatchEvent(new Event('focus'));
            window.dispatchEvent(new Event('online'));
        });
        assert.equal(firstPageRequests, 3, `${label}: automatic retries stay bounded (${firstPageUrls.join(' | ')})`);

        await retry.click();
        await expect(page.getByText('Home feed startup fixture 1', { exact: true }).first()).toBeVisible({ timeout: 20000 });
        assert.equal(firstPageRequests, 4, `${label}: manual recovery succeeds with one new request`);
    }
    catch(error) {
        throw new Error(`${label}: ${firstPageRequests} first-page requests (${firstPageUrls.join(' | ')})\n${error.message}`, { cause: error });
    }
    finally {
        await context.close();
    }
}

async function verifyHomeTap(browserType, contextOptions, label) {
    const context = await browserType.newContext(contextOptions);
    const page = await context.newPage();
    let refreshed = 0;
    await page.route('**/api/timeline/feed?**', async route => {
        const params = new URL(route.request().url()).searchParams;
        if ((params.get('filter[refresh_reason]') || params.get('refresh_reason')) !== 'home_tap') {
            return route.continue();
        }
        const response = await route.fetch();
        const payload = await response.json();
        payload.data.find(post => post.type !== 'ad').content = 'Home tap updated fixture';
        refreshed++;
        await route.fulfill({ response, json: payload });
    });
    try {
        await page.goto(`${origin}/__ad-builder/start?entry=home-feed-startup`);
        await expect(page.getByText('Home feed startup fixture 1', { exact: true }).first()).toBeVisible({ timeout: 20000 });
        await expect(page.getByRole('button', { name: 'New posts', exact: true })).toHaveCount(0);
        await page.getByRole('link', { name: 'Home', exact: true }).filter({ visible: true }).first().click();
        await expect(page.getByText('Home tap updated fixture', { exact: true }).first(),
            `${label}: Home tap applies the returned snapshot`).toBeVisible({ timeout: 20000 });
        assert.equal(refreshed, 1, `${label}: one refresh per tap`);
    } finally {
        await context.close();
    }
}

async function verifyCachedRefreshFailure(browserType, contextOptions, label) {
    const context = await browserType.newContext(contextOptions);
    const page = await context.newPage();
    let homeTapFailures = 0;
    let updateRetries = 0;

    await page.route('**/api/timeline/feed?**', async route => {
        const params = new URL(route.request().url()).searchParams;
        const reason = params.get('filter[refresh_reason]') || params.get('refresh_reason');
        if(reason === 'home_tap') {
            homeTapFailures++;
            await route.fulfill({ status: 503, json: { message: 'Fixture refresh unavailable' } });
            return;
        }
        if(reason === 'update') updateRetries++;
        await route.continue();
    });

    try {
        await page.goto(`${origin}/__ad-builder/start?entry=home-feed-startup`);
        await expect(page.getByText('Home feed startup fixture 1', { exact: true }).first()).toBeVisible({ timeout: 20000 });
        await page.getByRole('link', { name: 'Home', exact: true }).filter({ visible: true }).first().click();
        const refreshStatus = page.getByRole('status').filter({ hasText: 'Could not refresh the Home feed.' });
        await expect(refreshStatus,
            `${label}: failed refresh remains visible beside cached posts`).toBeVisible({ timeout: 10000 });
        assert.ok(homeTapFailures >= 1, `${label}: Home refresh request was intercepted as unavailable`);

        const updateRetriesBeforeManual = updateRetries;
        await page.getByRole('button', { name: 'Retry', exact: true }).click();
        await expect(refreshStatus).toHaveCount(0, { timeout: 10000 });
        await expect.poll(() => updateRetries, `${label}: retry issues one incremental update request`).toBe(updateRetriesBeforeManual + 1);
    }
    finally {
        await context.close();
    }
}

async function verifyHomeReturnRefresh(browserType, contextOptions, label) {
    const context = await browserType.newContext(contextOptions);
    const page = await context.newPage();
    let entryRefreshes = 0;
    let returningHome = false;
    let returnRefreshClaimed = false;
    let returnPayload = null;
    let initialPayload = null;
    const firstPageSnapshots = [];
    const requestReasons = [];
    page.on('request', request => {
        if(new URL(request.url()).pathname !== '/api/timeline/feed') return;
        const params = new URL(request.url()).searchParams;
        requestReasons.push(params.get('filter[refresh_reason]') || params.get('refresh_reason') || 'missing');
    });
    page.on('response', async response => {
        if(new URL(response.url()).pathname !== '/api/timeline/feed' || response.status() !== 200) return;
        const params = new URL(response.url()).searchParams;
        if((params.get('filter[type]') || params.get('type')) !== 'for_you'
            || (params.get('filter[page]') || params.get('page')) !== '1'
            || (params.get('filter[refresh_reason]') || params.get('refresh_reason')) === 'update') return;
        try {
            const payload = await response.json();
            const feedPosts = Array.isArray(payload?.data)
                ? payload.data
                : (Array.isArray(payload?.data?.data) ? payload.data.data : []);
            if(feedPosts.some(post => post.type !== 'ad')) firstPageSnapshots.push(payload);
        }
        catch {}
    });

    await page.route('**/api/timeline/feed?**', async route => {
        const params = new URL(route.request().url()).searchParams;
        const reason = params.get('filter[refresh_reason]') || params.get('refresh_reason');
        const isHomeRoute = new URL(page.url()).pathname === '/';
        if(!returningHome || !isHomeRoute || !['update', 'warm'].includes(reason)) return route.continue();
        if(returnRefreshClaimed) {
            await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(returnPayload) });
            return;
        }
        returnRefreshClaimed = true;

        const response = await route.fetch();
        const payload = await response.json();
        const feedPosts = Array.isArray(payload?.data)
            ? payload.data
            : (Array.isArray(payload?.data?.data) ? payload.data.data : null);
        assert.ok(feedPosts, `${label}: Home return update response has a post list`);
        const sourcePosts = Array.isArray(initialPayload?.data)
            ? initialPayload.data
            : (initialPayload?.data?.data || []);
        const firstPost = sourcePosts.find(post => post.type !== 'ad');
        assert.ok(firstPost, `${label}: Home return has a captured organic post to use as an update fixture`);
        feedPosts.splice(0, feedPosts.length, {
            ...structuredClone(firstPost),
            id: Number(firstPost.id) + 1000000000,
            hash_id: `home-return-${label.toLowerCase().replace(/[^a-z0-9]+/g, '-')}`,
            content: 'Home return auto-refresh fixture',
        });
        returnPayload = payload;
        entryRefreshes++;
        await route.fulfill({ response, json: payload });
    });

    try {
        await page.goto(`${origin}/__ad-builder/start?entry=home-feed-startup`);
        await expect(page.getByText('Home feed startup fixture 1', { exact: true }).first()).toBeVisible({ timeout: 20000 });
        await expect(page.getByRole('button', { name: 'New posts', exact: true })).toHaveCount(0);
        if(!contextOptions.isMobile) {
            await page.addStyleTag({ content: 'html, body { height: auto !important; min-height: 2000px !important; overflow-y: auto !important; }' });
        }
        const anchorPost = page.getByText('Home feed startup fixture 2', { exact: true }).first();
        await anchorPost.evaluate(element => window.scrollTo(0, Math.max(0, window.scrollY + element.getBoundingClientRect().top - 200)));
        await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
        const visibleAnchor = await page.locator('[data-virtualized-item-key]').evaluateAll(elements => {
            const visible = elements.map(item => ({
                key: item.getAttribute('data-virtualized-item-key'),
                top: item.getBoundingClientRect().top,
                bottom: item.getBoundingClientRect().bottom
            })).filter(item => item.bottom > 0 && item.top < window.innerHeight)
                .sort((left, right) => left.top - right.top)[0];
            return visible ? { key: visible.key, top: visible.top } : null;
        });
        assert.ok(visibleAnchor?.key, `${label}: topmost visible Home post has a stable virtualized key`);
        await expect.poll(() => firstPageSnapshots.some(payload => {
            const posts = Array.isArray(payload?.data) ? payload.data : (payload?.data?.data || []);
            return posts.some(post => String(post.hash_id || post.id) === visibleAnchor.key);
        }), `${label}: captured first page includes the visible post`).toBe(true);
        initialPayload = firstPageSnapshots.findLast(payload => {
            const posts = Array.isArray(payload?.data) ? payload.data : (payload?.data?.data || []);
            return posts.some(post => String(post.hash_id || post.id) === visibleAnchor.key);
        });
        if(contextOptions.isMobile) {
            await page.locator('.mobile-safe-navbar .grid > div:nth-child(2) button').click();
        }
        else {
            await page.getByRole('link', { name: 'Explore' }).click();
        }
        await page.waitForURL(url => url.pathname.endsWith('/explore/posts'));
        await page.waitForTimeout(350);

        returningHome = true;
        await page.getByRole('link', { name: 'Home', exact: true }).filter({ visible: true }).first().click();
        await page.waitForURL(url => url.pathname === '/');
        await expect.poll(() => entryRefreshes, `${label}: Home route entry fetches fresh posts (${requestReasons.join(', ')})`).toBe(1);
        await page.waitForTimeout(300);
        const restoredAnchorPosition = await page.locator('[data-virtualized-item-key]').evaluateAll((elements, anchor) => {
            const item = elements.find(element => element.getAttribute('data-virtualized-item-key') === anchor.key);
            if(!item) return null;
            const rect = item.getBoundingClientRect();
            return rect.bottom > 0 && rect.top < window.innerHeight
                ? { top: rect.top, scrollY: window.scrollY, maxScrollY: document.scrollingElement.scrollHeight - document.scrollingElement.clientHeight, atScrollBoundary: window.scrollY <= 1 || window.scrollY >= document.scrollingElement.scrollHeight - document.scrollingElement.clientHeight - 1 }
                : null;
        }, visibleAnchor);
        const scrollAncestors = await page.locator('[data-virtualized-item-key]').first().evaluate(element => {
            const ancestors = [];
            for(let current = element; current; current = current.parentElement) {
                const style = getComputedStyle(current);
                if(current.scrollHeight > current.clientHeight + 1 || ['auto', 'scroll'].includes(style.overflowY)) {
                    ancestors.push({ tag: current.tagName, id: current.id, className: String(current.className).slice(0, 80), overflowY: style.overflowY, scrollTop: current.scrollTop, scrollHeight: current.scrollHeight, clientHeight: current.clientHeight });
                }
            }
            return ancestors;
        });
        assert.ok(restoredAnchorPosition !== null,
            `${label}: the saved visible post remains in the viewport after Home refresh (anchor=${JSON.stringify(visibleAnchor)}, scrollY=${await page.evaluate(() => window.scrollY)}, scrollAncestors=${JSON.stringify(scrollAncestors)}, mounted=${JSON.stringify(await page.locator('[data-virtualized-item-key]').evaluateAll(elements => elements.map(element => ({ key: element.getAttribute('data-virtualized-item-key'), top: Math.round(element.getBoundingClientRect().top), bottom: Math.round(element.getBoundingClientRect().bottom) }))))})`);
        assert.ok(Math.abs(restoredAnchorPosition.top - visibleAnchor.top) <= 64 || restoredAnchorPosition.atScrollBoundary,
            `${label}: the retained post stays within the 64px anchor tolerance unless the document has reached its scroll boundary (${visibleAnchor.top}px -> ${JSON.stringify(restoredAnchorPosition)}, scrollAncestors=${JSON.stringify(scrollAncestors)})`);
        await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'instant' }));
        await expect(page.getByText('Home return auto-refresh fixture', { exact: true }).first(),
            `${label}: the fresh post is available at the top of the feed without a New posts button`).toBeVisible({ timeout: 7000 });
    }
    finally {
        await context.close();
    }
}

try {
    await expect.poll(async () => fetch(origin).then(response => response.ok).catch(() => false)).toBe(true);
    browser = await chromium.launch({ channel: 'chrome' });
    try {
        safari = await webkit.launch();
    }
    catch {
        console.warn('WebKit mobile scenario skipped: Playwright WebKit browser is not installed.');
    }

    if(!['1', 'mobile', 'desktop', 'route'].includes(process.env.HOME_FEED_RETURN_ONLY)) {
        await verifyStartup(browser, {
            ...devices['Pixel 5'],
            userAgent: `${devices['Pixel 5'].userAgent} ZulorsAndroidApp`,
        }, 'Android Chrome/WebView-like mobile');
        await verifyRetryRecovery(browser, {
            ...devices['Pixel 5'],
            userAgent: `${devices['Pixel 5'].userAgent} ZulorsAndroidApp`,
        }, 'Android Chrome/WebView-like mobile');
        await verifyStartup(browser, { viewport: { width: 1440, height: 900 } }, 'Desktop Chromium');
        await verifyRetryRecovery(browser, { viewport: { width: 1440, height: 900 } }, 'Desktop Chromium');
        await verifyHomeTap(browser, devices['Pixel 5'], 'Android mobile');
        await verifyHomeTap(browser, { viewport: { width: 1440, height: 900 } }, 'Desktop Chromium');
        await verifyCachedRefreshFailure(browser, devices['Pixel 5'], 'Android mobile');
        await verifyCachedRefreshFailure(browser, { viewport: { width: 1440, height: 900 } }, 'Desktop Chromium');
    }
    if(!['desktop', 'route'].includes(process.env.HOME_FEED_RETURN_ONLY)) {
        await verifyHomeReturnRefresh(browser, { ...devices['Pixel 5'], isMobile: true }, 'Android mobile');
    }
    if(!['mobile'].includes(process.env.HOME_FEED_RETURN_ONLY)) {
        await verifyHomeReturnRefresh(browser, { viewport: { width: 1440, height: 900 } }, 'Desktop Chromium');
    }
    if(safari) {
        await verifyStartup(safari, {
            ...devices['iPhone 13'],
            isMobile: true,
            hasTouch: true,
        }, 'iPhone Safari/WebKit');
        await verifyRetryRecovery(safari, {
            ...devices['iPhone 13'],
            isMobile: true,
            hasTouch: true,
        }, 'iPhone Safari/WebKit');
    }

    console.log(`Home feed startup request coalescing passed on mobile Chromium and desktop Chromium${safari ? ' and WebKit mobile' : ''}.`);
}
finally {
    await browser?.close();
    await safari?.close();
    server.kill('SIGTERM');
    await rm(scratch, { recursive: true, force: true });
}
