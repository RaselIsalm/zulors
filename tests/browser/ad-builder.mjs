import assert from 'node:assert/strict';
import { spawn, execFileSync } from 'node:child_process';
import { mkdtemp, writeFile, mkdir } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { chromium, expect } from '@playwright/test';

const root = path.resolve(import.meta.dirname, '../..');
const scratch = await mkdtemp(path.join(tmpdir(), 'zulors-ad-builder-'));
const port = Number(process.env.AD_TEST_PORT || 8794);
const origin = `http://127.0.0.1:${port}`;
await writeFile(path.join(scratch, 'testing.sqlite'), '');
const env = { ...process.env, APP_ENV: 'testing', APP_KEY: 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
  APP_URL: origin, DB_CONNECTION: 'sqlite', DB_DATABASE: path.join(scratch, 'testing.sqlite'),
  AD_BUILDER_TEST_DIR: scratch, BROADCAST_CONNECTION: 'null', CACHE_STORE: 'array', SESSION_DRIVER: 'file',
  QUEUE_CONNECTION: 'sync', MAIL_MAILER: 'array', BACKUP_EMAIL: 'tests@example.test', MAIL_FROM_ADDRESS: 'tests@example.test', MAIL_FROM_NAME: 'Testing' };
execFileSync('php', ['tests/browser/ad-builder-setup.php'], { cwd: root, env, stdio: 'pipe' });
if (env.AD_TEST_FFMPEG) execFileSync(env.AD_TEST_FFMPEG, ['-hide_banner', '-loglevel', 'error', '-f', 'lavfi', '-i', 'testsrc2=size=180x320:rate=12', '-t', '2', '-c:v', 'libx264', '-pix_fmt', 'yuv420p', path.join(scratch, 'public/vertical.mp4')]);
const server = spawn('php', ['-d', 'upload_max_filesize=60M', '-d', 'post_max_size=64M', '-S', `127.0.0.1:${port}`, '-t', 'public', 'tests/browser/ad-builder-router.php'], { cwd: root, env, stdio: ['ignore', 'pipe', 'pipe'] });
let serverLog = '';
server.stdout.on('data', chunk => { serverLog += chunk; });
server.stderr.on('data', chunk => { serverLog += chunk; });
let browser;
const errors = [];
const screenshots = process.env.AD_TEST_SCREENSHOTS || path.join(scratch, 'screenshots');
await mkdir(screenshots, { recursive: true });
async function ready() {
  for (let i = 0; i < 40; i++) {
    try { if ((await fetch(`${origin}/up`)).ok) return; } catch {}
    await new Promise(resolve => setTimeout(resolve, 250));
  }
  throw new Error('Local ad test server did not start.');
}
async function start(page, options = '') {
  page.on('response', response => {
    if (response.status() >= 400 && response.request().method() === 'POST') {
      console.error(`HTTP ${response.status()} ${new URL(response.url()).pathname}`);
    }
  });
  page.on('requestfailed', request => { if (request.method() === 'POST') console.error(request.failure()?.errorText, new URL(request.url()).pathname); });
  const response = await page.goto(`${origin}/__ad-builder/start?${options}`);
  assert.equal(new URL(page.url()).pathname, '/business/ads/create', `Unexpected page: ${page.url()}`);
  assert.ok(response.ok(), `Builder response: ${response.status()}`);
  await page.locator('[data-ad-builder]').waitFor();
  await page.waitForFunction(() => Boolean(window.Livewire?.all().length));
}
async function next(page) {
  const current = Number(await page.locator('.ad-eyebrow').innerText().then(t => t.match(/Step (\d+)/)[1]));
  await page.locator('.ad-section-body:visible button[type=submit]').click();
  await page.waitForFunction(step => document.querySelector('.ad-eyebrow')?.textContent.includes(`Step ${step + 1}`), current)
    .catch(async error => {
      console.error(`Failed to advance from step ${current}`, await page.locator('.ad-error-summary:visible').allTextContents());
      throw error;
    });
  await expect(page.locator('[data-ad-builder]')).toHaveAttribute('data-ad-pending', '');

}
async function review(page) { for (let i = 0; i < 5; i++) await next(page); await page.locator('.ad-preview-card').waitFor(); }
async function bounds(page, width) {
  const play = page.locator('.ad-preview-card').getByRole('button', { name: 'Play video', exact: true });
  const video = page.locator('.ad-preview-card video');
  if (await video.count() && await video.getAttribute('src') === null) {
    await play.click();
  }
  await page.waitForFunction(() => {
    const media = document.querySelector('.ad-preview-media img, .ad-preview-media video');
    return media && (media.tagName === 'VIDEO' ? media.readyState >= 1 : media.naturalWidth > 0);
  });
  const box = await page.evaluate(() => {
    const card = document.querySelector('.ad-preview-card');
    const media = card?.querySelector('img:not(.ad-preview-profile img), video');
    const footer = document.querySelector('.ad-action-footer');
    const rect = card?.getBoundingClientRect();
    const footerTop = footer?.getBoundingClientRect().top;
    return { overflow: document.documentElement.scrollWidth - innerWidth, width: rect?.width, height: rect?.height, viewport: innerHeight,
      footerBelow: footerTop >= document.querySelector('.ad-review-summary').getBoundingClientRect().bottom,
      mediaFit: media ? getComputedStyle(media).objectFit : null, footerPosition: footer ? getComputedStyle(footer).position : null,
      broken: media?.tagName === 'IMG' ? !media.complete || !media.naturalWidth : false };
  });
  assert.ok(box.overflow <= 1, `No horizontal overflow at ${width}: ${JSON.stringify(box)}`);
  assert.ok(box.width <= 440 && box.width <= width, `Preview stays within its column at ${width}`);
  await expect(page.locator('.ad-preview-card')).toHaveCSS('overflow-y', 'clip');
  assert.equal(box.mediaFit, 'contain');
  assert.equal(box.broken, false, 'Media loads');
  assert.equal(box.footerPosition, 'static');
  assert.ok(box.footerBelow, 'Footer does not overlay review content');
}
try {
  browser = await chromium.launch({ headless: true, executablePath: process.env.AD_TEST_CHROMIUM || undefined });
  await ready();
  const responsiveness = await browser.newPage({ viewport: { width: 390, height: 844 }, reducedMotion: 'reduce' });
  responsiveness.on('pageerror', error => errors.push(error.message));
  await start(responsiveness, 'kind=portrait');
  let requests = 0;
  let heldRequest;
  let releaseRequest;
  let abortNext = false;
  await responsiveness.route(/\/livewire(?:-[^/]+)?\/update(?:\?.*)?$/, async route => {
    if (route.request().method() !== 'POST') return route.continue();
    requests++;
    if (abortNext) {
      abortNext = false;
      return route.abort();
    }
    if (heldRequest) {
      const pause = heldRequest;
      heldRequest = null;
      await pause;
    }
    await route.continue();
  });
  const choice = responsiveness.getByRole('button', { name: /Boost existing post/ });
  await choice.click();
  assert.equal(await choice.getAttribute('aria-pressed'), 'true');
  assert.equal(await responsiveness.getByLabel('Campaign title *', { exact: true }).isVisible(), false);
  await responsiveness.getByRole('button', { name: /Create new ad/ }).click();
  await responsiveness.locator('#ad-picker-objective').click();
  await responsiveness.getByRole('dialog', { name: 'Objective' }).getByRole('button', { name: 'Messages' }).click();
  assert.equal(requests, 0, 'Source and objective change immediately without a Livewire request');
  const captureNextRequest = () => { heldRequest = new Promise(resolve => { releaseRequest = resolve; }); };
  const builder = responsiveness.locator('[data-ad-builder]');
  const continueAt = step => responsiveness.locator(`[data-ad-step="${step}"] button[type=submit]`);
  const back = () => responsiveness.getByRole('button', { name: 'Back', exact: true }).filter({ visible: true }).click();
  const at = step => expect(builder).toHaveAttribute('data-ad-visible-step', String(step));
  captureNextRequest();
  const before = await continueAt(1).boundingBox();
  await continueAt(1).click();
  await expect(continueAt(1)).toHaveAttribute('aria-busy', 'true');
  await expect(continueAt(1).getByText('Checking…')).not.toHaveClass('invisible');
  assert.deepEqual(await continueAt(1).boundingBox(), before, 'Progress uses the same button geometry');
  await at(1);
  releaseRequest();
  await at(2);
  await expect(continueAt(2)).toBeEnabled();
  assert.equal(requests, 1);

  const localStart = performance.now();
  await back();
  await at(1);
  await continueAt(1).click();
  await at(2);
  assert.equal(requests, 1, 'Back and previously validated Continue send zero requests');
  console.log(`PASS Back and Continue without a request in ${Math.round(performance.now() - localStart)} ms (Playwright)`);

  captureNextRequest();
  await continueAt(2).click();
  await expect(continueAt(2)).toHaveAttribute('aria-busy', 'true');
  await back();
  await at(1);
  await continueAt(1).click();
  await at(2);
  await continueAt(2).click();
  await expect(continueAt(2)).toBeDisabled();
  releaseRequest();
  await at(3);
  assert.equal(requests, 2, 'Back and a repeated Continue reuse in-flight validation');
  const ctaPicker = responsiveness.locator('#ad-picker-cta_type');
  const buttonName = responsiveness.getByLabel('Button name *', { exact: true });
  const beforePresets = requests;
  for (const label of ['Visit website', 'Sign up']) {
    await ctaPicker.click();
    await responsiveness.getByRole('dialog', { name: 'Button action (Call to action)' }).getByRole('button', { name: label, exact: true }).click();
    await expect(buttonName).toHaveValue(label);
  }
  assert.equal(requests, beforePresets, 'CTA preset and name change together without waiting for a request');
  await buttonName.fill('Join our list');
  await responsiveness.locator('#input-formData-target_url').fill('https://example.com/join');
  captureNextRequest();
  await continueAt(3).click();
  await expect(continueAt(3).getByText('Checking…')).not.toHaveClass('invisible');
  await back();
  await at(2);
  releaseRequest();
  await expect(builder).toHaveAttribute('data-ad-pending', '');
  await at(2);
  const beforeLocal = requests;
  await continueAt(2).click();
  await at(3);
  assert.equal(requests, beforeLocal, 'Late validation did not replace the current step');

  const destination = responsiveness.locator('#input-formData-target_url');
  await destination.fill('example.com/older');
  captureNextRequest();
  await continueAt(3).click();
  await expect.poll(() => heldRequest === null).toBe(true);
  await destination.fill('https://example.com/newer');
  releaseRequest();
  await expect(builder).toHaveAttribute('data-ad-pending', '');
  await at(3);
  await expect(destination).toHaveValue('https://example.com/newer');
  await expect(buttonName).toHaveValue('Join our list');

  abortNext = true;
  await continueAt(3).click();
  await expect(responsiveness.getByText(/try again/i).filter({ visible: true })).toBeVisible();
  await at(3);
  await expect(destination).toHaveValue('https://example.com/newer');
  await expect(continueAt(3)).toBeEnabled();
  captureNextRequest();
  await continueAt(3).click();
  await expect(continueAt(3).getByText('Checking…')).not.toHaveClass('invisible');
  await responsiveness.waitForTimeout(2200);
  await at(3);
  releaseRequest();
  await at(4);
  await expect(continueAt(4)).toBeEnabled();
  await expect(continueAt(4)).not.toHaveAttribute('aria-busy', 'true');
  await back();
  await at(3);
  await expect(destination).toHaveValue('https://example.com/newer');
  await responsiveness.close();
  console.log('PASS immediate control changes and Back with a held Livewire request');

  for (const width of [390, 1440]) {
    const page = await browser.newPage({ viewport: { width, height: 900 }, reducedMotion: 'reduce' });
    page.on('pageerror', error => errors.push(error.message));
    await start(page, 'kind=portrait&picker=1');
    const builder = page.locator('[data-ad-builder]');
    const postPanel = page.locator('[data-ad-source-panel="post"]');
    const creativePanel = page.locator('[data-ad-source-panel="creative"]');
    const dialog = page.getByRole('dialog', { name: 'All active posts' });
    const proceed = page.locator('[data-ad-step="1"] button[type=submit]');
    let releaseStep;
    let stepPaused;
    let browseRequests = 0;
    await page.route(/\/livewire(?:-[^/]+)?\/update(?:\?.*)?$/, async route => {
      const calls = route.request().postDataJSON().components.flatMap(component => component.calls);
      if (calls.some(call => call.method === 'browseBoostPosts')) browseRequests++;
      if (calls.some(call => call.method === 'nextStep') && stepPaused) await stepPaused;
      await route.continue();
    });
    const holdStep = () => { stepPaused = new Promise(resolve => { releaseStep = resolve; }); };
    try {
      await page.getByRole('button', { name: /^Boost existing post/ }).click();
      holdStep();
      await proceed.click();
      await expect(builder).toHaveAttribute('data-ad-visible-step', '1');
      await expect(proceed).toHaveAttribute('aria-busy', 'true');
      assert.equal(browseRequests, 0);
      releaseStep();
      await postPanel.getByRole('button', { name: /^Select post/ }).click();
      await expect(dialog.getByRole('button', { name: /Picker post 1/ })).toBeVisible();
      assert.equal(browseRequests, 1);
      await page.keyboard.press('Escape');
      await page.locator('[data-ad-step="2"]').getByRole('button', { name: 'Back' }).click();
      await expect(builder).toHaveAttribute('data-ad-pending', '');

      await page.getByRole('button', { name: /^Create new ad/ }).click();
      holdStep();
      await proceed.click();
      await expect(builder).toHaveAttribute('data-ad-visible-step', '1');
      await expect(proceed).toHaveAttribute('aria-busy', 'true');
      releaseStep();
      await expect(builder).toHaveAttribute('data-ad-pending', '');
      await expect(creativePanel).toBeVisible();
      console.log(`PASS both source panels and the post picker at ${width}px with held validation`);
    } finally {
      releaseStep?.();
      await page.close();
    }
  }

  for (const [width, height, theme, postCount] of [[320, 740, 'dark', 0], [390, 844, 'light', 100], [768, 1024, 'dark', 1], [1440, 900, 'light', 100]]) {
    const picker = await browser.newPage({ viewport: { width, height }, hasTouch: width < 768, reducedMotion: 'reduce' });
    picker.on('pageerror', error => errors.push(error.stack ?? error.message));
    picker.on('console', message => {
      if (message.text().includes('Alpine Expression Error')) errors.push(message.text());
    });
    await start(picker, `kind=portrait&theme=${theme}&picker=${postCount}`);
    await picker.getByRole('button', { name: /Boost existing post/ }).click();
    await next(picker);
    const trigger = picker.getByRole('button', { name: /^Select post/ });
    const dialog = picker.getByRole('dialog', { name: 'All active posts' });
    const results = dialog.locator('[data-ad-post-result]');
    const scrollHeight = await picker.locator('body').evaluate(body => body.scrollHeight);
    let releaseBrowse;
    const browsePaused = new Promise(resolve => { releaseBrowse = resolve; });
    await picker.route(/\/livewire(?:-[^/]+)?\/update(?:\?.*)?$/, async route => {
      if (route.request().postDataJSON().components.some(component => component.calls.some(call => call.method === 'browseBoostPosts'))) {
        await browsePaused;
      }
      await route.continue();
    });
    await trigger.click();
    await expect(dialog).toBeVisible({ timeout: 1000 });
    await expect(dialog.getByText('Loading posts…')).toBeVisible();
    assert.equal(await picker.locator('body').evaluate(body => body.scrollHeight), scrollHeight);
    releaseBrowse();
    await expect(results).toHaveCount(Math.min(12, postCount));
    const box = await dialog.boundingBox();
    assert.ok(box.x >= 0 && box.x + box.width <= width + 1 && box.y >= 0 && box.y + box.height <= height + 1);
    assert.ok(await picker.evaluate(() => document.documentElement.scrollWidth <= innerWidth), 'Picker creates no horizontal scrolling');
    if (postCount === 0) {
      await expect(dialog.getByText('You have no active posts available to boost.')).toBeVisible();
    } else if (postCount === 100) {
      await expect(results.first()).toContainText('Picker post 1');
      await dialog.getByRole('button', { name: 'Load more posts' }).click();
      await expect(results).toHaveCount(24);
      await expect(results.last()).toContainText('Picker post 24');
      await dialog.getByRole('combobox', { name: 'Sort posts' }).selectOption('views');
      await expect(results).toHaveCount(12);
      await expect(results.first()).toContainText('Picker post 100');
      const search = dialog.getByRole('searchbox', { name: 'Search posts' });
      if (width === 390) {
        await picker.route(/\/livewire(?:-[^/]+)?\/update(?:\?.*)?$/, route => route.fulfill({
          status: 503, contentType: 'text/plain', body: 'Temporarily unavailable',
        }), { times: 1 });
        await search.fill('Picker post 99');
        await expect(dialog.getByText('Posts could not be loaded.')).toBeVisible();
        await dialog.getByRole('button', { name: 'Retry' }).click();
        await expect(results).toHaveCount(1);
      }
      await search.fill('missing');
      await expect(dialog.getByText('No posts match your search.')).toBeVisible();
      await search.fill('Picker post 99');
      await expect(results).toHaveCount(1);
    }
    if (postCount > 0) {
      const selectedCard = picker.locator('[data-ad-selected-post]');
      let releaseSelection;
      const selectionPaused = new Promise(resolve => { releaseSelection = resolve; });
      let rejectReplacement = false;
      await picker.route(/\/livewire(?:-[^/]+)?\/update(?:\?.*)?$/, async route => {
        const data = route.request().postDataJSON();
        const selection = data.components.flatMap(component => component.calls).find(call => call.method === 'chooseBoostPost');
        if (selection) {
          await selectionPaused;
          if (rejectReplacement) {
            selection.params = [-1];
            return route.continue({ postData: JSON.stringify(data) });
          }
        }
        await route.fallback();
      });
      await results.first().click();
      await expect(dialog.getByText('Attaching post…')).toBeVisible({ timeout: 1000 });
      releaseSelection();
      await expect(dialog).toBeHidden();
      const expected = postCount === 100 ? 'Picker post 99' : 'Picker post 1';
      await expect(selectedCard).toContainText(expected);
      const replace = picker.getByRole('button', { name: 'Replace post' });
      await expect(replace).toBeFocused();
      await replace.click();
      await expect(results).toHaveCount(Math.min(12, postCount));
      await dialog.getByRole('searchbox').fill(expected);
      await expect(dialog.getByRole('button', { name: new RegExp(expected), pressed: true })).toBeVisible();
      await picker.keyboard.press('Escape');
      await expect(dialog).toBeHidden();
      await expect(replace).toBeFocused();
      if (postCount === 100) {
        await replace.click();
        await results.first().waitFor();
        rejectReplacement = true;
        await results.first().click();
        await expect(dialog.getByText('This post is no longer available to boost. Choose another post.')).toBeVisible();
        rejectReplacement = false;
        await results.first().click();
        await expect(dialog).toBeHidden();
        await expect(selectedCard).toContainText('Picker post 1');
        await picker.getByRole('button', { name: 'Save Draft' }).click();
        await picker.getByText('Draft saved. You can return to this campaign later.', { exact: true }).waitFor();
        await picker.reload();
        await next(picker);
        await expect(selectedCard).toContainText('Picker post 1');
        for (let step = 2; step < 6; step++) await next(picker);
        await expect(picker.locator('.ad-preview-card')).toContainText('Published caption 1');
        await picker.getByRole('button', { name: 'Edit Creative', exact: true }).click();
      }
      await picker.getByRole('button', { name: 'Remove post' }).click();
      await expect(trigger).toBeFocused();
      await expect(selectedCard).toHaveCount(0);
    } else {
      await picker.keyboard.press('Escape');
      await expect(trigger).toBeFocused();
    }
    await picker.close({ runBeforeUnload: false });
    console.log(`PASS post picker ${theme} at ${width}×${height} with ${postCount} posts`);
  }

  if (env.AD_TEST_FFMPEG) {
    const preview = await browser.newPage({ viewport: { width: 430, height: 932 } });
    const adRequests = [];
    preview.on('request', request => {
      if (/\/(api\/ads|ads\/[^/]+\/message)(\/|$)/.test(new URL(request.url()).pathname)) adRequests.push(request.url());
    });
    preview.on('pageerror', error => errors.push(error.message));
    await start(preview, 'kind=video&placement_preview=1');
    await next(preview);
    const approvedCrop = preview.locator('#reels-crop-y').locator('..').getByRole('checkbox');
    await Promise.all([
      preview.waitForResponse(response => response.ok() && response.request().postData()?.includes('setReelsCrop')),
      approvedCrop.check(),
    ]);
    for (let step = 2; step < 6; step++) await next(preview);
    await expect(preview.locator('.ad-sections .ad-review-summary aside.ad-budget-summary')).toBeVisible();
    const placements = preview.getByRole('tablist', { name: 'Preview placement' });
    const card = preview.locator('.ad-preview-card');
    await card.getByRole('button', { name: 'Send Message' }).click();
    const messenger = preview.getByRole('dialog', { name: 'Messenger preview' });
    await expect(messenger).toContainText('Ask about the offer.');
    await preview.keyboard.press('Escape');
    const feedTab = placements.getByRole('tab', { name: 'Feed' });
    const reelTab = placements.getByRole('tab', { name: 'Reels' });
    await feedTab.focus();
    await preview.keyboard.press('ArrowRight');
    await expect(reelTab).toBeFocused();
    await expect(feedTab).toHaveAttribute('aria-selected', 'true');
    await preview.keyboard.press('Enter');
    await expect(card).toHaveAttribute('data-placement', 'reels');
    const reel = card.locator('.ad-preview-reel');
    const rect = await reel.boundingBox();
    assert.ok(Math.abs(rect.width / rect.height - 9 / 16) < .02);
    await card.getByRole('button', { name: 'Safe zone' }).click();
    await expect(reel).toHaveClass(/has-safe-zone/);
    await expect(reel.locator('video')).not.toHaveAttribute('src', /.+/);
    await card.getByRole('button', { name: 'Play video', exact: true }).click();
    await preview.waitForFunction(() => document.querySelector('.ad-preview-reel video')?.currentTime > 0);
    await placements.getByRole('tab', { name: 'Mobile Explore Card' }).click();
    await expect(card).toHaveAttribute('data-placement', 'sidebar');
    await expect(card.locator('video')).toHaveCount(1);
    assert.deepEqual(adRequests, [], 'Preview never sends ad or Messenger events');
    await preview.close();
    console.log('PASS mobile Reels, Sidebar, Messenger preview and no ad events');
  }

  const sizes = [[320,740], [375,812], [390,844], [412,915], [768,1024], [1024,768], [1366,768], [1440,900], [1920,1080]];
  for (const theme of ['light', 'dark']) {
    for (const [width, height] of (process.env.AD_TEST_QUICK ? [] : sizes)) {
      const page = await browser.newPage({ viewport: { width, height }, reducedMotion: 'reduce' });
      page.on('pageerror', error => errors.push(error.message));
      await start(page, `theme=${theme}&kind=vertical`);
      assert.equal(await page.locator('.ad-preview-card').count(), 0, 'No preview before setup');
      assert.equal(await page.locator('.ad-action-footer').count(), 0, 'No final footer before review');
      await review(page);
      if (await page.locator('.ad-budget-summary').count()) {
        await expect(page.locator('.ad-sections .ad-review-summary aside.ad-budget-summary')).toBeVisible();
      }
      await expect(page.locator('.ad-review-panel .ad-budget-summary')).toHaveCount(0);
      await expect(page.locator('.ad-preview-card').getByText(/^(Like|Comment|Share|Save)$/)).toHaveCount(0);
      const order = await page.evaluate(() => {
        const preview = document.querySelector('.ad-review-panel').getBoundingClientRect();
        const details = document.querySelector('.ad-sections').getBoundingClientRect();
        return { previewTop: preview.top, previewLeft: preview.left, detailsTop: details.top, detailsRight: details.right };
      });
      if (width < 880) assert.ok(order.previewTop < order.detailsTop, 'Preview comes before Edit cards on narrow screens');
      if (width === 1440) assert.ok(order.previewLeft >= order.detailsRight, 'Preview is beside Edit cards on desktop');
      await page.locator('.ad-preview-media img').waitFor();
      await page.waitForFunction(() => document.querySelector('.ad-preview-media img')?.naturalWidth > 0);
      await bounds(page, width);
      assert.notEqual(await page.locator('[data-ad-builder]').getAttribute('data-ad-dirty'), 'true', 'Review navigation does not change data');
      await page.screenshot({ path: path.join(screenshots, `${theme}-${width}.png`), fullPage: true });
      await page.getByRole('button', { name: 'Edit Audience & budget', exact: true }).click();
      await page.getByLabel('Total budget *', { exact: true }).fill('35');
      await page.getByLabel('Total budget *', { exact: true }).blur();
      await page.waitForFunction(() => document.querySelector('[data-ad-builder]').dataset.adDirty === 'true');
      assert.equal(await page.locator('.ad-preview-card').isVisible(), false);
      await page.close({ runBeforeUnload: false });
      console.log(`PASS ${theme} ${width}x${height}: review, bounds and editing`);
    }
  }
  const page = await browser.newPage({ viewport: { width: 390, height: 844 } });
  page.on('pageerror', error => errors.push(error.message));
  await start(page, 'kind=empty');
  await page.getByRole('button', { name: 'Continue', exact: true }).filter({ visible: true }).click();
  await page.locator('.ad-error-summary').waitFor();
  await page.getByLabel('Campaign title *').fill('Resumable campaign');
  await page.getByRole('button', { name: 'Save Draft', exact: true }).click();
  await page.getByText('Draft saved. You can return to this campaign later.', { exact: true }).waitFor();
  await page.reload();
  assert.equal(await page.getByLabel('Campaign title *').inputValue(), 'Resumable campaign');
  await next(page);
  await expect(page.getByText('Reels video (optional)', { exact: true })).toHaveCount(0);
  const images = page.locator('#ad-file-creative, #ad-file-images').filter({ visible: true });
  await expect(images).toHaveJSProperty('multiple', true);
  await images.setInputFiles(['portrait.png', 'landscape.png'].map(file => path.join(scratch, 'public', file)));
  await page.getByText('portrait.png', { exact: true }).waitFor();
  const uploadImages = page.locator('.ad-upload .ad-photo-gallery img');
  await expect(uploadImages).toHaveCount(2);
  const frames = await uploadImages.evaluateAll(images => images.map(image => {
    const { width, height } = image.getBoundingClientRect();
    return { width, height, fit: getComputedStyle(image).objectFit };
  }));
  assert.deepEqual(frames[0], frames[1], 'Portrait and landscape images have the same editing frame');
  assert.ok(frames[0].width > 0 && frames[0].width <= 120 && frames[0].height === frames[0].width);
  assert.equal(frames[0].fit, 'contain');
  await next(page);
  await page.getByLabel('Ad caption *', { exact: true }).fill('A caption for a new advertisement.');
  await next(page);
  await page.getByLabel('Total budget *', { exact: true }).fill('20');
  await next(page);
  await next(page);
  await expect(page.locator('.ad-preview-card .ad-photo-gallery img')).toHaveCount(2);
  await page.getByRole('button', { name: 'Submit for review', exact: true }).click();
  await page.getByRole('button', { name: 'Confirm submission', exact: true }).click();
  await page.waitForURL('**/business/ads');
  await page.getByText('Campaign submitted for review. Delivery starts after approval and available funding.', { exact: true }).waitFor();
  console.log('PASS validation, draft reload, upload, review, confirmation and publish');
  await page.close();
  for (const kind of ['square', 'landscape', ...(env.AD_TEST_FFMPEG ? ['video'] : [])]) {
    const p = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    p.on('pageerror', error => errors.push(error.message));
    await start(p, `kind=${kind}`); await review(p); await bounds(p, 1440);
    if (kind !== 'video') {
      const card = p.locator('.ad-preview-card');
      await p.getByRole('tablist', { name: 'Preview placement' }).getByRole('tab', { name: 'Sidebar' }).click();
      await expect(card).toHaveAttribute('data-placement', 'sidebar');
      assert.ok((await card.boundingBox()).width <= 300, 'Sidebar uses a narrower card');
      const sidebarPhoto = card.locator('.ad-preview-media img');
      await expect(sidebarPhoto).toBeVisible();
      await sidebarPhoto.evaluate(image => image.decode());
      assert.ok(await sidebarPhoto.evaluate(image => (
        image.naturalWidth > 0 && Math.abs(image.clientWidth / image.clientHeight - image.naturalWidth / image.naturalHeight) < .02
      )), 'Sidebar preserves the creative proportions');
    }
    if (kind === 'video') {
      await p.locator('.ad-preview-media video').evaluate(async video => { await video.play(); });
      await p.waitForFunction(() => document.querySelector('.ad-preview-media video')?.currentTime > 0);
      await p.getByRole('tablist', { name: 'Preview placement' }).getByRole('tab', { name: 'Sidebar' }).click();
    }
    await p.screenshot({ path: path.join(screenshots, `${kind}.png`), fullPage: true });
    await p.close();
  }
  if (env.AD_TEST_FFMPEG && env.AD_TEST_FFPROBE) {
    const video = await browser.newPage({ viewport: { width: 390, height: 844 } });
    video.on('pageerror', error => errors.push(error.message));
    await start(video, 'kind=square');
    await next(video);
    await video.getByRole('button', { name: 'Video', exact: true }).click();
    await expect(video.locator('#ad-file-creative')).toHaveJSProperty('multiple', false);
    await video.locator('#ad-file-creative').setInputFiles(path.join(scratch, 'public/vertical.mp4'));
    await video.getByText('vertical.mp4', { exact: true }).waitFor();
    for (let i = 0; i < 4; i++) await next(video);
    await bounds(video, 390);
    await video.getByRole('button', { name: 'Save Draft', exact: true }).click();
    await video.getByText('Draft saved. You can return to this campaign later.', { exact: true }).waitFor();
    await video.reload();
    await review(video);
    await bounds(video, 390);
    const dimensions = await video.locator('.ad-preview-media video').evaluate(element => [element.videoWidth, element.videoHeight]);
    assert.deepEqual(dimensions, [180, 320]);
    await video.close();
    console.log('PASS video upload, original proportions and persisted draft playback');
  }
  assert.deepEqual(errors, [], 'No browser JavaScript errors');
  console.log(`Screenshots: ${screenshots}`);
} catch (error) {
  await writeFile(path.join(scratch, 'server.log'), serverLog);
  for (const page of (browser?.contexts() || []).flatMap(context => context.pages())) {
    await page.screenshot({ path: path.join(scratch, 'failure.png'), fullPage: true }).catch(() => {});
    await writeFile(path.join(scratch, 'failure.html'), await page.content()).catch(() => {});
  }
  console.error(`Browser artifacts: ${scratch}`);
  throw error;
} finally { await browser?.close(); server.kill('SIGTERM'); }
