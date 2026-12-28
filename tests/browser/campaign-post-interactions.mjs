import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import { mkdtemp, writeFile, copyFile, rm } from 'node:fs/promises';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { chromium, devices, expect } from '@playwright/test';

const root = path.resolve(import.meta.dirname, '../..');
const scratch = await mkdtemp(path.join(tmpdir(), 'zulors-post-ads-'));
const socket = createServer();
await new Promise(resolve => socket.listen(0, '127.0.0.1', resolve));
const port = socket.address().port;
await new Promise(resolve => socket.close(resolve));
const origin = 'http://127.0.0.1:' + port;
const env = {
    ...process.env, APP_ENV: 'testing', APP_URL: origin, AD_BUILDER_TEST_DIR: scratch,
    APP_KEY: 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=', DB_CONNECTION: 'sqlite',
    DB_DATABASE: path.join(scratch, 'testing.sqlite'), CACHE_STORE: 'array', QUEUE_CONNECTION: 'sync',
    SESSION_DRIVER: 'file', BROADCAST_CONNECTION: 'null', MAIL_MAILER: 'array',
    BACKUP_EMAIL: 'tests@example.test', MAIL_FROM_ADDRESS: 'tests@example.test',
};
await writeFile(env.DB_DATABASE, '');
execFileSync('php', ['tests/browser/ad-builder-setup.php'], { cwd: root, env });
const video = path.join(scratch, 'public/vertical.mp4');
execFileSync('ffmpeg', ['-hide_banner', '-loglevel', 'error', '-f', 'lavfi', '-i', 'testsrc2=size=180x320:rate=12',
    '-t', '4', '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-movflags', '+faststart', video]);
await copyFile(video, path.join(scratch, 'public/original.mp4'));
const fixture = JSON.parse(execFileSync('php', ['tests/browser/campaign-post-seed.php'], { cwd: root, env }));
const server = spawn('php', ['-S', '127.0.0.1:' + port, '-t', 'public', 'tests/browser/ad-builder-router.php'], { cwd: root, env });
let serverLog = '';
server.stderr.on('data', data => { serverLog = (serverLog + data).slice(-5000); });
let browser;
try {
    await expect.poll(async () => fetch(origin + '/up').then(response => response.ok).catch(() => false)).toBe(true);
    browser = await chromium.launch({ channel: 'chrome' });
    for (const [layout, device] of [['mobile', devices['iPhone 13']], ['desktop', {viewport: {width: 1440,height: 950}}]]) {
        const page = await browser.newPage(device);
        const errors = [];
        const postCalls = [];
        page.on('pageerror', error => errors.push(error.message));
        page.on('request', request => {
            if (/\/api\/(ads\/engage|timeline\/post\/)/.test(request.url())) {
                postCalls.push({ url: request.url(), data: request.postDataJSON() });
            }
        });
        await page.goto(origin + '/__ad-builder/start?entry=home-feed-startup');
        const card = page.locator(`[data-campaign-id="${fixture.ad}"][data-campaign-placement="feed"]`);
        await expect(card).toBeVisible({ timeout: 20000 });
        const promo = card.locator('.ad-feed-attachment');
        if (process.env.CAMPAIGN_NO_CTA === '1') { await expect(promo).toBeVisible(); await expect(promo.locator('a')).toHaveCount(0); }
        else {
            await promo.scrollIntoViewIfNeeded();
            const [title, cta] = await promo.evaluate(bar => [bar.querySelector('p').getBoundingClientRect().left, bar.querySelector('a').getBoundingClientRect().left]);
            assert.ok(title < cta);
        }
        await expect(card.getByRole('button', { name: 'Comments', exact: true })).toBeVisible();
        await expect(card.getByRole('link', { name: 'Views', exact: true })).toHaveAttribute('href', new RegExp(fixture.hash));
        const react = card.getByRole('button', { name: /add.*reaction/i });
        await react.click();
        const reactionResult = page.waitForResponse(r => r.url().includes('/post/reaction/add'));
        await (layout === 'mobile' ? card.locator('button[title]').filter({has: page.locator('img[alt="Reaction"]')}).first() : card.locator('swiper-slide [title]').first()).click();
        assert.ok((await reactionResult).ok());
        assert.equal(postCalls.find(call => call.url.includes('/post/reaction/add')).data.post_id, fixture.post);
        await card.getByRole('link', {name:'Views',exact:true}).click();
        await expect(page).toHaveURL(new RegExp('/publication/' + fixture.hash));
        await page.goBack();
        const share = card.getByRole('button', { name: 'Share post', exact: true });
        const shareResponse = page.waitForResponse(response => response.url().includes('/post/share/add'));
        await share.click();
        assert.ok((await shareResponse).ok());
        assert.equal(postCalls.find(call => call.url.includes('/post/share/add')).data.id, fixture.post);
        if (layout === 'desktop') {
            await page.goto(origin + '/publication/' + fixture.hash);
            const sidebar = page.locator(`[data-campaign-id="${fixture.ad}"][data-campaign-placement="sidebar"]`);
            await expect(sidebar).toBeVisible({timeout:16000});
            await expect(sidebar.getByRole('button', {name:'Comments',exact:true})).toBeVisible();
            await expect(sidebar.getByRole('link', {name:'Views',exact:true})).toHaveAttribute('href',new RegExp(fixture.hash));
            const sidebarShare=page.waitForResponse(r=>r.url().includes('/post/share/add'));
            await sidebar.getByRole('button',{name:'Share post',exact:true}).click();
            assert.ok((await sidebarShare).ok());
            console.log('desktop sidebar: standard post controls visible, real share and view link passed');
        }
        if (layout === 'mobile') {
            await expect(page.getByText('Copy link', { exact: true })).toBeVisible();
            await page.keyboard.press('Escape');
            await page.goto(origin + '/explore/reels/' + fixture.hash + '?ad_id=' + fixture.ad);
            const reel = page.locator('[data-reel-id="' + fixture.hash + '"]').filter({ hasText: 'Reviewed campaign engagement fixture' });
            await expect(reel.locator('video')).toHaveAttribute('data-ad-creative-id', /[0-9]+/);
            const thread = page.waitForResponse(response => response.url().includes('/post/' + fixture.hash + '/comment-threads'));
            await reel.getByRole('button', { name: 'Comments', exact: true }).click();
            assert.ok((await thread).ok());
            await expect(page.getByRole('combobox', { name: 'Sort' })).toHaveValue('relevant');
            const editor = page.getByRole('textbox', { name: 'Enter your comment...' });
            await editor.fill('Fixture reply from the sponsored Reel');
            const write = page.waitForResponse(response => response.request().method() === 'POST'
                && response.url().includes('/post/comment/'));
            await editor.locator('xpath=ancestor::form').getByRole('button').last().click();
            assert.ok((await write).ok());
            await expect(page.getByText('Fixture reply from the sponsored Reel', { exact: true })).toBeVisible();
        } else {
            await page.goto(origin + '/explore/reels/' + fixture.hash + '?ad_id=' + fixture.ad);
            const reel = page.locator('[data-reel-id="' + fixture.hash + '"]').filter({ hasText: 'Reviewed campaign engagement fixture' });
            await expect(reel.locator('video')).toHaveAttribute('data-ad-creative-id', /[0-9]+/);
            await expect(reel.getByRole('link', {name:'Views',exact:true})).toHaveAttribute('href', new RegExp(fixture.hash));
            await expect(reel.locator('a[href*="ad_placement=reels"]')).toHaveAttribute('href', new RegExp(fixture.hash));
        }
        assert.ok(!postCalls.some(call => call.url.includes('/ads/engage')));
        assert.deepEqual(errors, []);
        console.log(layout + ': creative campaign real post reaction/share/view link; Reels media/comments passed; CTA=' + (process.env.CAMPAIGN_NO_CTA !== '1'));
        await page.close();
    }
} catch (error) {
    console.error(serverLog);
    throw error;
} finally {
    await browser?.close();
    server.kill();
    await rm(scratch, { recursive: true, force: true });
}
