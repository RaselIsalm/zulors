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
        await page.getByRole('link', { name: 'Home', exact: true }).filter({ visible: true }).first().click();
        await expect(page.getByText('Home tap updated fixture', { exact: true }).first(),
            `${label}: Home tap applies the returned snapshot`).toBeVisible({ timeout: 20000 });
        assert.equal(refreshed, 1, `${label}: one refresh per tap`);
    } finally {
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
