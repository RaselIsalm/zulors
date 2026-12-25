import assert from 'node:assert/strict';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { mkdtemp, readFile, rm, mkdir } from 'node:fs/promises';
import { execFileSync } from 'node:child_process';
import { tmpdir } from 'node:os';
import { build, preview } from 'vite';
import vue from '@vitejs/plugin-vue';
import { chromium } from 'playwright';

const root = fileURLToPath(new URL('../../', import.meta.url));
const scratch = await mkdtemp(path.join(tmpdir(), 'zulors-creator-ui-'));
const output = process.env.CREATOR_SCREENSHOT_DIR || path.join(tmpdir(), 'zulors-creator-screenshots');
await mkdir(output, { recursive: true });
const manifest = JSON.parse(await readFile(path.join(root, 'public/build/manifest.json'), 'utf8'));
const messages = JSON.parse(execFileSync('php', ['-r', 'echo json_encode(require "lang/en/api/index.php");'], { cwd: root, encoding: 'utf8' }));
await build({ configFile: false, envFile: false, publicDir: false, root, plugins: [vue()],
    define: { __CREATOR_MESSAGES__: JSON.stringify(messages), 'import.meta.env.VITE_API_BASE_URL': '""' },
    resolve: { dedupe: ['vue'], alias: { '@': path.join(root, 'resources/js/spa') } },
    build: { outDir: scratch, rollupOptions: { input: path.join(root, 'tests/browser/creator-ui.html') } }, logLevel: 'error' });
const server = await preview({ configFile: false, envFile: false, root, build: { outDir: scratch }, preview: { host: '127.0.0.1', port: 0 } });
let browser;
try {
    browser = await chromium.launch({ headless: true, ...(process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH ? { executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH } : {}) });
    const post = { id: 101, content_type: 'post', type: 'image', caption: 'Creator visual regression content', published_at: '2026-12-20T10:00:00Z', views: 10000, viewers: 47, qualified_views: 2500, engagement: 3, estimated_earnings_cents: 2500 };
    for (const width of [320, 360, 390, 430, 1024, 1280, 1440]) {
        for (const theme of ['light', 'dark']) {
            let payoutStatus = 'verified';
            const page = await browser.newPage({ viewport: { width, height: 900 }, colorScheme: theme });
            page.setDefaultTimeout(15000);
            const errors = [];
            page.on('pageerror', error => { if (errors.length < 3) errors.push(error.stack || error.message); });
            await page.route('**/build/**', async route => {
                const file = new URL(route.request().url()).pathname.replace('/build/', '');
                const body = await readFile(path.join(root, 'public/build', file));
                await route.fulfill({ body, contentType: file.endsWith('.css') ? 'text/css' : 'application/octet-stream' });
            });
            await page.route('**/tests/browser/creator-ui.html', async route => {
                const response = await route.fetch();
                const html = await response.text();
                const styles = `<link rel="stylesheet" href="/build/${manifest['resources/css/spa/apps/mobile/main.css'].file}">`
                    + (theme === 'dark' ? '<link rel="stylesheet" href="/build/assets/mobile-main-dark.css">' : '');
                await route.fulfill({ contentType: 'text/html', body: html.replace('</head>', styles+'</head>') });
            });
            await page.route('**/api/creator/**', async route => {
                const endpoint = new URL(route.request().url()).pathname;
                if (endpoint.endsWith('/payout-account') && route.request().method() === 'POST') payoutStatus = 'pending';
                const data = endpoint.endsWith('/status') ? { enabled: true, earning_eligible: payoutStatus === 'verified', followers: 500, minimum_followers: 500, payout_methods: ['bKash', 'Nagad', 'Bank Transfer'], payout_account: { status: payoutStatus, payment_method: 'bKash' }, application: { status: 'approved' } }
                    : endpoint.endsWith('/payout-account') ? { status: 'pending', payment_method: 'bKash' }
                    : endpoint.endsWith('/dashboard') ? { summary: { views: 10000, viewers: 47, engagement: 3, followers: 500, qualified_views: 2500, estimated_earnings_cents: 2500, wallet_balance: 25, wallet_currency: 'USD' }, content: [post], chart: [{ date: '2026-12-20', views: 10 }, { date: '2026-12-21', views: 20 }], community: { comments: [], followers: [] } }
                    : endpoint.endsWith('/content') ? { items: [post], has_more: false }
                    : { ...post, reach: 100, earnings_cents: 2500, reactions: [], traffic: [] };
                await route.fulfill({ json: { data } });
            });
            await page.goto(`http://127.0.0.1:${server.httpServer.address().port}/tests/browser/creator-ui.html`);
            await page.locator('nav[aria-label="Creator dashboard sections"]').waitFor();
            await page.locator('.apexcharts-canvas').waitFor();
            const fits = async label => assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), `${label}: overflow at ${width}/${theme}`);
            await fits('Home');
            await page.screenshot({ path: path.join(output, `${width}-${theme}-home.png`), fullPage: true, animations: 'disabled' });
            await page.getByRole('button', { name: 'Content', exact: true }).click();
            await page.getByRole('button', { name: 'Insights', exact: true }).waitFor();
            await fits('Content');
            await page.getByRole('button', { name: 'Insights', exact: true }).click();
            try { await page.getByRole('heading', { name: 'Post insights', exact: true }).waitFor(); }
            catch (error) { await page.screenshot({ path: path.join(output, 'dialog-failure.png'), fullPage: true }); throw error; }
            await fits('Insights');
            await page.screenshot({ path: path.join(output, `${width}-${theme}-insights.png`), animations: 'disabled' });
            await page.keyboard.press('Escape');
            await page.getByRole('heading', { name: 'Post insights', exact: true }).waitFor({ state: 'hidden' });
            await page.getByRole('button', { name: 'Monetize', exact: true }).click();
            await fits('Monetize');
            await page.getByText('Verified payout method: bKash').waitFor();
            await page.getByRole('button', { name: 'Update payout details', exact: true }).click();
            await page.getByLabel('Payout details').fill('01700000000 updated payout account');
            await page.getByRole('button', { name: 'Submit for verification', exact: true }).click();
            await page.getByText('Payout details are waiting for admin verification. Qualified views will not earn until verified.').first().waitFor();
            await fits('Payout verification');
            assert.deepEqual(errors.slice(0, 3), [], `Browser errors at ${width}/${theme}`);
            assert.deepEqual(await page.evaluate(() => window.creatorUiErrors), [], 'Vue rendering errors');
            await page.close();
        }
    }
    console.log(`Creator UI: 14 viewport/theme combinations passed; screenshots: ${output}`);
} finally { await browser?.close(); await new Promise(resolve => server.httpServer.close(resolve)); await rm(scratch, { recursive: true, force: true }); }
