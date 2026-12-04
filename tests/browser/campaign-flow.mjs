import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import { mkdtemp, rm, writeFile } from 'node:fs/promises';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { chromium, expect } from '@playwright/test';

const socket = createServer();
await new Promise(resolve => socket.listen(0, '127.0.0.1', resolve));
const port = socket.address().port;
await new Promise(resolve => socket.close(resolve));
const origin = 'http://127.0.0.1:' + port;
const scratch = await mkdtemp(path.join(tmpdir(), 'zulors-campaign-e2e-'));
const database = path.join(scratch, 'testing.sqlite');
await writeFile(database, '');
const env = {
    ...process.env, APP_ENV: 'testing', APP_KEY: 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
    APP_URL: origin, DB_CONNECTION: 'sqlite', DB_DATABASE: database, AD_BUILDER_TEST_DIR: scratch,
    BROADCAST_CONNECTION: 'null', CACHE_STORE: 'array', SESSION_DRIVER: 'file', QUEUE_CONNECTION: 'sync',
    MAIL_MAILER: 'array', BACKUP_EMAIL: 'tests@example.test', MAIL_FROM_ADDRESS: 'tests@example.test',
};
execFileSync('php', ['tests/browser/ad-builder-setup.php'], { env, stdio: 'inherit' });
const server = spawn('php', ['-S', '127.0.0.1:' + port, '-t', 'public', 'tests/browser/ad-builder-router.php'], { env, stdio: ['ignore', 'ignore', 'pipe'] });
let serverOutput = '';
server.stderr.on('data', output => { serverOutput += output; });
let browser;

try {
    for (let attempt = 0; attempt < 50; attempt++) {
        try { if ((await fetch(origin + '/up')).ok) break; } catch {}
        await new Promise(resolve => setTimeout(resolve, 100));
    }
    browser = await chromium.launch({ executablePath: process.env.AD_TEST_CHROMIUM || undefined });
    for (const width of [320, 390, 1440]) {
        const context = await browser.newContext({ viewport: { width, height: 900 } });
        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', error => { if (error.message !== 'WebSocket closed without opened.') { errors.push(error.message); console.error(error.message); } });
        const builder = page.locator('[data-ad-builder]');
        const section = number => builder.locator('[data-ad-step="' + number + '"]');
        const documents = [];
        const adEvents = [];
        page.on('request', request => {
            if (request.resourceType() === 'document') documents.push(request.url());
            if (/\/api\/(?:ads|.*messenger|.*wallet)\//.test(new URL(request.url()).pathname)) adEvents.push(request.url());
        });
        await page.goto(origin + '/__ad-builder/start?entry=edit', { waitUntil: 'domcontentloaded' });
        const editUrl = page.url();
        await expect(builder).toHaveAttribute('data-ad-visible-step', '6');
        await expect(builder.getByRole('tab', { name: 'Feed', exact: true })).toBeVisible();

        if (width === 1440) {
            const second = await context.newPage();
            await second.goto(editUrl, { waitUntil: 'domcontentloaded' });
            await expect(second.locator('[data-ad-visible-step="6"]')).toBeVisible();
            const name = builder.getByLabel('Campaign name', { exact: true });
            await name.fill('Newest server save');
            await expect(builder.getByRole('status').filter({ hasText: 'Unsaved changes' })).toBeVisible();
            await expect(builder.getByRole('status').filter({ hasText: 'Saved ·' })).toBeVisible();
            await second.getByLabel('Campaign name', { exact: true }).fill('Preserved conflicting draft');
            await expect(second.getByRole('button', { name: 'Save as new draft' })).toBeVisible();
            await second.getByRole('button', { name: 'Save as new draft' }).click();
            await expect(second).not.toHaveURL(editUrl);
            await expect(second.getByLabel('Campaign name', { exact: true })).toHaveValue('Preserved conflicting draft');
            await expect(second.locator('[data-ad-visible-step="6"]')).toBeVisible();
            await second.close();
            await name.fill('Independent ' + width);
        }
        const baselineDocuments = documents.length;
        await section(6).getByRole('button', { name: 'Edit Campaign information' }).click();
        await expect(section(1)).toBeVisible();
        const headline = section(1).locator('[name="formData.title"]');
        await headline.fill('');
        await section(1).getByRole('button', { name: 'Continue' }).click();
        await expect(headline).toBeFocused();
        await expect(builder).toHaveAttribute('data-ad-visible-step', '1');
        await headline.fill('Campaign preview at ' + width);
        if (width < 1024) await builder.locator('details.ad-review-preview > summary').click();
        await builder.getByRole('tab', { name: width < 1024 ? 'Mobile Explore Card' : 'Sidebar', exact: true }).click();
        await expect(builder.locator('zulors-ad-preview')).toContainText('Campaign preview at ' + width);
        await builder.getByRole('tab', { name: 'Feed', exact: true }).click();

        const patch = page.waitForRequest(request => request.method() === 'PATCH' && request.url().endsWith('/draft'));
        const patchResponse = page.waitForResponse(response => response.request().method() === 'PATCH' && response.url().endsWith('/draft'));
        let release;
        const gate = new Promise(resolve => { release = resolve; });
        await page.route('**/business/ads/*/draft', async route => { await gate; await route.continue(); });
        try {
            await builder.getByLabel('Campaign name', { exact: true }).fill('Before autosave ' + width);
            await patch;
            const samples = await builder.evaluate(async element => {
                const measurements = [];
                for (let index = 0; index < 30; index++) {
                    const forward = index % 2 === 0;
                    const button = element.querySelector(forward
                        ? '[data-ad-step="1"] button[type="submit"]' : '[data-ad-step="2"] .ad-step-actions button[type="button"]');
                    const start = performance.now();
                    button.click();
                    const expected = forward ? '2' : '1';
                    const panel = element.querySelector('[data-ad-step="' + expected + '"]');
                    do {
                        await new Promise(requestAnimationFrame);
                    } while (performance.now() - start < 250
                        && (element.dataset.adVisibleStep !== expected || !panel.getClientRects().length));
                    if (element.dataset.adVisibleStep !== expected || !panel.getClientRects().length) {
                        throw new Error('Step ' + expected + ' did not become visible at sample ' + index
                            + ' (active ' + element.dataset.adVisibleStep + ')');
                    }
                    measurements.push(performance.now() - start);
                }
                return measurements.sort((a, b) => a - b);
            });
            const p95 = samples[Math.ceil(samples.length * .95) - 1];
            assert.ok(p95 <= 200, 'Step navigation p95 was ' + p95 + ' ms');
            console.log(width + 'px: navigation p95 ' + Math.round(p95) + ' ms with autosave held');
            for (let current = 1; current <= 5; current++) {
                const next = section(current).locator('button[type="submit"]');
                await expect(next).toBeEnabled();
                await next.click();
                await expect(section(current + 1)).toBeVisible();
            }
            await expect(builder.getByRole('tab', { name: 'Feed', exact: true })).toBeVisible();
            assert.equal(documents.length, baselineDocuments, 'Switching steps should keep the current document');
            assert.deepEqual(adEvents, [], 'Preview should not make delivery, wallet, or messaging calls');
        } finally {
            release();
            await patchResponse;
        }
        await page.unrouteAll({ behavior: 'wait' });

        if (width === 320) {
            await section(6).getByRole('button', { name: 'Edit Content & CTA' }).click();
            await section(3).locator('#ad-picker-cta_type').click();
            const picker = section(3).locator('#ad-picker-cta_type-dialog');
            await expect(picker).toBeVisible();
            assert.equal(await page.evaluate(() => window.ZulorsNativeBack.handle()), true);
            await expect(picker).toBeHidden();
            await expect(section(3)).toBeVisible();
            assert.equal(await page.evaluate(() => window.ZulorsNativeBack.handle()), true);
            await expect(section(2)).toBeVisible();
            await builder.getByRole('button', { name: 'Review & preview', exact: true }).click();
            await expect(section(6)).toBeVisible();
        }

        if (width === 390) {
            const draftRoute = '**/business/ads/*/draft';
            await page.route(draftRoute, route => route.abort('internetdisconnected'));
            await builder.getByLabel('Campaign name', { exact: true }).fill('Recover after reload');
            await expect(builder.getByRole('status').filter({ hasText: 'Could not save' })).toBeVisible();
            page.once('dialog', dialog => dialog.accept());
            await page.reload({ waitUntil: 'domcontentloaded' });
            await expect(builder.getByRole('button', { name: 'Recover changes' })).toBeVisible();
            await page.unroute(draftRoute);
            await builder.getByRole('button', { name: 'Recover changes' }).click();
            await expect(builder.getByLabel('Campaign name', { exact: true })).toHaveValue('Recover after reload');
            await expect(builder.getByRole('status').filter({ hasText: 'Saved ·' })).toBeVisible();
        }

        await builder.getByLabel('Campaign name', { exact: true }).fill('Independent ' + width);
        await builder.getByRole('button', { name: 'Save & Exit', exact: true }).click();
        await expect(page).toHaveURL(/type=draft/);
        await page.getByRole('link', { name: 'Independent ' + width, exact: true }).click();
        await expect(page).toHaveURL(editUrl);
        await expect(builder).toHaveAttribute('data-ad-visible-step', '6');
        await expect(builder.getByRole('tab', { name: 'Feed', exact: true })).toBeVisible();
        await expect(builder.getByRole('button', { name: 'Recover changes' })).toBeHidden();

        await builder.getByRole('button', { name: 'Submit for review', exact: true }).click();
        await expect(builder.getByRole('button', { name: 'Confirm submission' })).toBeVisible();
        await builder.getByRole('button', { name: 'Confirm submission' }).click();
        await expect(page).toHaveURL(origin + '/business/ads');
        await expect(page.getByRole('row').filter({ hasText: 'Independent ' + width })).toContainText('In Review');
        if (width === 1440) {
            await page.goto(origin + '/business/ads/create', { waitUntil: 'domcontentloaded' });
            await page.locator('[data-campaign-create] button:visible').last().click();
            await expect(page).not.toHaveURL(editUrl);
            await expect(builder).toHaveAttribute('data-ad-visible-step', '1');
            await expect(builder.getByLabel('Campaign name', { exact: true })).toHaveValue('');
            await section(1).locator('[name="formData.title"]').fill('Fresh campaign with image');
            await section(1).getByRole('button', { name: 'Continue' }).click();
            const image = section(2).locator('#ad-file-creative');
            await image.setInputFiles(path.join(scratch, 'public', 'portrait.png'));
            await expect(builder.locator('zulors-ad-preview [role="tabpanel"] img[src^="blob:"]:visible')).toBeVisible();
            await section(2).getByRole('button', { name: 'Continue' }).click();
            await expect(section(3)).toBeVisible();
        }
        assert.deepEqual(errors, []);
        console.log(width + 'px: inline validation, Continue during autosave, immediate preview, draft resume and submission passed');
        await context.close();
    }
} catch (error) {
    console.error(serverOutput.slice(-4000));
    throw error;
} finally {
    await browser?.close();
    server.kill();
    await rm(scratch, { recursive: true, force: true });
}
