import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const origin = 'https://testing.zulors.com';
const account = JSON.parse(await readFile(process.env.CAMPAIGN_QA_ACCOUNT, 'utf8'));
const widths = (process.env.CAMPAIGN_QA_WIDTHS || '320,390,1440').split(',').map(Number);
const samples = Number(process.env.CAMPAIGN_QA_SAMPLES || 20);
const delay = Number(process.env.CAMPAIGN_QA_DELAY_MS || 0);
const proxy = process.env.CAMPAIGN_QA_PROXY;
const browser = await chromium.launch({ executablePath: process.env.AD_TEST_CHROMIUM || undefined });
const percentile = values => Math.round([...values].sort((a, b) => a - b)[Math.ceil(values.length * .95) - 1]);

try {
    const login = await browser.newContext();
    const signIn = await login.newPage();
    await signIn.goto(origin + '/auth/login');
    await signIn.locator('[name="authCreds.login"]').fill(account.login);
    if (!await signIn.locator('[name="authCreds.password"]').isVisible()) {
        await signIn.locator('form button[type=submit]').first().click();
    }
    await signIn.locator('[name="authCreds.password"]').fill(account.password);
    await signIn.locator('form button[type=submit]').first().click();
    await signIn.waitForURL(url => url.pathname !== '/auth/login', { timeout: 30000 });
    const storageState = await login.storageState();
    await login.close();

    for (const width of widths) {
        const context = await browser.newContext({ viewport: { width, height: 900 }, hasTouch: width < 768, storageState });
        const page = await context.newPage();
        await page.addInitScript(() => {
            window.campaignMetrics = [];
            window.addEventListener('business:navigation-metric', event => window.campaignMetrics.push(event.detail));
        });
        await page.route(url => url.origin === origin, async route => {
            const url = new URL(route.request().url());
            const headers = await route.request().allHeaders();
            if (delay && headers['x-business-shell'] === '1' && /^\/business\/ads\/(create|\d+\/edit)$/.test(url.pathname)) {
                await new Promise(resolve => setTimeout(resolve, delay));
            }
            if (!proxy || !/^\/(?:business\/ads|build|livewire)(?:[/-]|$)/.test(url.pathname)) return route.continue();
            const response = await route.fetch({
                url: proxy + url.pathname + url.search,
                headers: { ...headers, host: url.host, 'x-forwarded-proto': 'https' }, maxRedirects: 0,
            });
            return route.fulfill({ response });
        });

        for (const type of ['create', 'continue']) {
            const runs = [];
            for (let index = 0; index < samples; index++) {
                await page.goto(origin + '/business/ads?type=draft&q=QA%20editor%20latency', { waitUntil: 'domcontentloaded' });
                await page.waitForFunction(() => history.state?.businessShell);
                const trigger = type === 'create' ? page.locator('[data-campaign-create]:visible').first()
                    : page.getByRole('row').filter({ hasText: 'QA editor latency' }).getByRole('link', { name: 'Continue', exact: true });
                await trigger.click();
                await expect(page.locator('[data-ad-builder]')).toBeVisible({ timeout: 20000 });
                await expect(page.locator('#campaign-name')).toBeEditable();
                const metrics = await page.waitForFunction(() => window.campaignMetrics.find(metric => Number.isFinite(metric.editorReadyMs)));
                const ready = await metrics.jsonValue();
                const visible = await page.evaluate(() => window.campaignMetrics.find(metric => Number.isFinite(metric.editorVisibleMs))?.editorVisibleMs);
                assert.ok(Number.isFinite(visible));
                runs.push({ visible, ready: ready.editorReadyMs, request: ready.requestMs, download: ready.downloadMs,
                    parse: ready.parseMs, render: ready.renderMs, server: ready.serverTiming });
            }
            const summary = { width, type, delay, samples, visible: percentile(runs.map(run => run.visible)), ready: percentile(runs.map(run => run.ready)) };
            console.log(JSON.stringify({ ...summary, runs }));
            if (delay) assert.ok(summary.visible <= 150, JSON.stringify(summary));
        }
        await context.close();
    }
} finally {
    await browser.close();
}
