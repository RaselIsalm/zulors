import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import { mkdtemp, writeFile, copyFile, rm } from 'node:fs/promises';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { chromium, devices, expect } from '@playwright/test';

const hardening = process.env.CAMPAIGN_HARDENING === '1';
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
    ...(hardening ? Object.fromEntries(['LIFECYCLE','MUTATIONS','QUALIFIED_VIEWS','INSIGHTS','SYNC','RETIRE_AD_API'].map(flag=>['POST_ENGAGEMENT_'+flag,'true'])) : {}),
    ...(process.env.CAMPAIGN_DELIVERY==='1'?{CAMPAIGN_DELIVERY_ENABLED:'true',ADS_CAMPAIGN_DELIVERY_DIAGNOSTICS:'true'}:{}),
    BACKUP_EMAIL: 'tests@example.test', MAIL_FROM_ADDRESS: 'tests@example.test',
};
await writeFile(env.DB_DATABASE, '');
execFileSync('php', ['tests/browser/ad-builder-setup.php'], { cwd: root, env });
const video = path.join(scratch, 'public/vertical.mp4');
execFileSync('ffmpeg', ['-hide_banner', '-loglevel', 'error', '-f', 'lavfi', '-i', 'testsrc2=size=180x320:rate=12',
    '-t', '4', '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-movflags', '+faststart', video]);
await copyFile(video, path.join(scratch, 'public/original.mp4'));
const fixture = JSON.parse(execFileSync('php', ['tests/browser/campaign-post-seed.php'], { cwd: root, env }));
const apiHeaders = async page => ({Accept:'application/json',Referer:origin+'/', 'X-XSRF-TOKEN':decodeURIComponent((await page.context().cookies()).find(c=>c.name==='XSRF-TOKEN')?.value || '')});
const server = spawn('php', ['-S', '127.0.0.1:' + port, '-t', 'public', 'tests/browser/ad-builder-router.php'], { cwd: root, env });
let serverLog = '';
server.stderr.on('data', data => { serverLog = (serverLog + data).slice(-5000); });
let browser;
try {
    await expect.poll(async () => fetch(origin + '/up').then(response => response.ok).catch(() => false)).toBe(true);
    browser = await chromium.launch({ channel: 'chrome' });
    for (const [layout, device] of [['mobile', devices['iPhone 13']], ['desktop', {viewport: {width: 1440,height: 950}}]]) {
        let context = await browser.newContext(device);
        let page = await context.newPage();
        const errors = [];
        const postCalls = [];
        page.on('pageerror', error => errors.push(error.message));
        page.on('request', request => {
            if (/\/api\/(ads\/engage|timeline\/post\/)/.test(request.url())) {
                postCalls.push({ url: request.url(), data: request.postDataJSON() });
            }
        });
        const freshViewer=async()=>{await context.close();context=await browser.newContext(device);page=await context.newPage();page.on('pageerror',error=>errors.push(error.message));await page.goto(origin+'/__ad-builder/start?entry=campaign-list');};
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
        if(!hardening) await expect(card.getByRole('link', { name: 'Views', exact: true })).toHaveAttribute('href', new RegExp(fixture.hash));
        else await expect(card.getByRole('button',{name:'Views',exact:true})).toBeVisible();
        const react = card.getByRole('button', { name: /add.*reaction/i });
        await react.click();
        const reactionResult = page.waitForResponse(r => r.url().includes('/post/reaction/add'));
        await (layout === 'mobile' ? card.locator('button[title]').filter({has: page.locator('img[alt="Reaction"]')}).first() : card.locator('swiper-slide [title]').first()).click();
        assert.ok((await reactionResult).ok());
        assert.equal(postCalls.find(call => call.url.includes('/post/reaction/add')).data.post_id, fixture.post);
        if(hardening){
            await card.getByRole('button',{name:'Views',exact:true}).click();
            const dialog=page.locator('dialog[open]');
            await expect(dialog.getByText(/50% visible/)).toBeVisible();
            await expect(dialog.getByText('Unique qualified viewers',{exact:true})).toHaveCount(0);
            await expect(dialog.getByRole('link',{name:'Open post'})).toHaveAttribute('href',new RegExp('/publication/'+fixture.hash));
            await page.keyboard.press('Escape');
        }else await card.getByRole('link', {name:'Views',exact:true}).click();
        if(!hardening){await expect(page).toHaveURL(new RegExp('/publication/' + fixture.hash));
        await page.goBack();}
        const share = card.getByRole('button', { name: 'Share post', exact: true });
        let shareAttempts=0;
        let retryKey;
        if(hardening) await page.route('**/post/share/add',async route=>{
            shareAttempts++;
            const key=route.request().headers()['x-post-mutation-id'];
            assert.ok(key,'Replay-safe share must include a mutation ID');
            if(!retryKey)retryKey=key; else assert.equal(key,retryKey);
            const response=await route.fetch();
            if(shareAttempts===1)await route.fulfill({status:503,contentType:'application/json',body:'{"message":"Simulated lost response"}'});
            else await route.fulfill({response});
        });
        const shareResponse = page.waitForResponse(response => response.url().includes('/post/share/add') && (!hardening || response.status()===200));
        await share.click();
        const shared = await shareResponse;
        assert.ok(shared.ok());
        if(hardening){assert.equal(shareAttempts,2);await page.unroute('**/post/share/add');
            const result=await shared.json();
            await expect(card.locator('[data-post-id]').first()).toHaveAttribute('data-post-share-count',String(result.data.shares_count.raw));
            const duplicate=await page.request.post(origin+'/api/timeline/post/share/add',{data:postCalls.find(call=>call.url.includes('/post/share/add')).data,headers:{'X-Post-Mutation-Id':retryKey,...await apiHeaders(page)}});
            const replay=await duplicate.json(); assert.ok(duplicate.ok(),JSON.stringify(replay)); assert.equal(replay.data.shares_count.raw,result.data.shares_count.raw);
            console.log(layout+': lost share response retried with same ID, no duplicate share');
        }
        assert.equal(postCalls.find(call => call.url.includes('/post/share/add')).data.id, fixture.post);
        if (layout === 'desktop') {
            if(process.env.CAMPAIGN_DELIVERY==='1') await freshViewer();
            await page.goto(origin + '/publication/' + fixture.hash);
            const sidebar = page.locator(`[data-campaign-id="${fixture.ad}"][data-campaign-placement="sidebar"]`);
            await expect(sidebar).toBeVisible({timeout:16000});
            await expect(sidebar.getByRole('button', {name:'Comments',exact:true})).toBeVisible();
            if(hardening) await expect(sidebar.getByRole('button',{name:'Views',exact:true})).toBeVisible();
            else await expect(sidebar.getByRole('link', {name:'Views',exact:true})).toHaveAttribute('href',new RegExp(fixture.hash));
            const sidebarShare=page.waitForResponse(r=>r.url().includes('/post/share/add'));
            await sidebar.getByRole('button',{name:'Share post',exact:true}).click();
            assert.ok((await sidebarShare).ok());
            if(hardening){
                const editor=page.getByRole('textbox',{name:'Enter your comment...'});
                await editor.fill('Desktop saved campaign comment');
                const saved=page.waitForResponse(r=>r.request().method()==='POST' && r.url().includes('/post/comment/create'));
                await editor.locator('xpath=ancestor::form').locator('button[type="submit"]').click();
                assert.ok((await saved).ok());
                await expect(page.getByText('Desktop saved campaign comment',{exact:true})).toBeVisible();
                const second=await page.context().newPage();
                await second.goto(origin+'/publication/'+fixture.hash);
                const original=second.locator('[data-post-id="'+fixture.post+'"]').first();
                await expect(original).toHaveAttribute('data-post-share-count',/\d+/);
                const before=Number(await original.getAttribute('data-post-share-count'));
                await page.bringToFront();
                const write=await page.request.post(origin+'/api/timeline/post/share/add',{data:{id:fixture.post,mutation_id:crypto.randomUUID()},headers:await apiHeaders(page)});assert.ok(write.ok());
                await second.bringToFront();
                await second.evaluate(()=>window.dispatchEvent(new Event('focus')));
                await expect(original).toHaveAttribute('data-post-share-count',String(before+1),{timeout:6000});
                await second.close();await page.bringToFront();
                console.log('desktop comment save and second-tab foreground refresh passed');
            }
            console.log('desktop sidebar: standard post controls visible, real share and view link passed');
        }
        if (layout === 'mobile') {
            await expect(page.getByText('Copy link', { exact: true })).toBeVisible();
            await page.keyboard.press('Escape');
            if(process.env.CAMPAIGN_DELIVERY==='1') await freshViewer();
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
            if(process.env.CAMPAIGN_DELIVERY==='1') await freshViewer();
            await page.goto(origin + '/explore/reels/' + fixture.hash + '?ad_id=' + fixture.ad);
            const reel = page.locator('[data-reel-id="' + fixture.hash + '"]').filter({ hasText: 'Reviewed campaign engagement fixture' });
            await expect(reel.locator('video')).toHaveAttribute('data-ad-creative-id', /[0-9]+/);
            if(hardening) await expect(reel.getByRole('button',{name:'Views',exact:true})).toBeVisible();
            else await expect(reel.getByRole('link', {name:'Views',exact:true})).toHaveAttribute('href', new RegExp(fixture.hash));
            await expect(reel.locator('a[href*="ad_placement=reels"]')).toHaveAttribute('href', new RegExp(fixture.hash));
        }
        assert.ok(!postCalls.some(call => call.url.includes('/ads/engage')));
        assert.deepEqual(errors, []);
        console.log(layout + ': creative campaign real post reaction/share/view link; Reels media/comments passed; CTA=' + (process.env.CAMPAIGN_NO_CTA !== '1'));
        await context.close();
    }
} catch (error) {
    console.error(serverLog);
    throw error;
} finally {
    await browser?.close();
    server.kill();
    await rm(scratch, { recursive: true, force: true });
}
