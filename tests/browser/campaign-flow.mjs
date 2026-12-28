import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import { mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { chromium, expect } from '@playwright/test';

const socket = createServer();
await new Promise(resolve => socket.listen(0, '127.0.0.1', resolve));
const port = socket.address().port;
await new Promise(resolve => socket.close(resolve));
const openPlacementPreview = builder => builder.getByRole('button', { name: 'View ad preview', exact: true }).click();
const closePlacementPreview = builder => builder.locator('.ad-review-preview').getByRole('button', { name: 'Close', exact: true }).click();

const origin = 'http://127.0.0.1:' + port;
const scratch = await mkdtemp(path.join(tmpdir(), 'zulors-campaign-e2e-'));
const database = path.join(scratch, 'testing.sqlite');
await writeFile(database, '');
const ffmpeg = process.env.AD_TEST_FFMPEG || 'ffmpeg';
const ffprobe = process.env.AD_TEST_FFPROBE || 'ffprobe';
const videoFixture = path.join(scratch, 'public', 'landscape.mp4');
const portraitVideoFixture = path.join(scratch, 'public', 'vertical.mp4');
const imageFixtures = {
    320: ['vertical', 360 / 640],
    390: ['portrait', 4 / 5],
    768: ['square', 1],
    1440: ['landscape', 16 / 9],
};

async function expectFullWidthFeedMedia(frame, mediaSelector, ratio) {
    await expect(frame).toBeVisible();
    await expect.poll(() => frame.evaluate((element, selector) => {
        const card = element.closest('.ad-preview-card');
        const bounds = element.getBoundingClientRect();
        const media = element.querySelector(selector);
        if (!media) return null;
        const mediaBounds = media.getBoundingClientRect();
        const left = card.getBoundingClientRect().left + card.clientLeft;
        return {
            fillsCard: Math.abs(bounds.left - left) <= 1 && Math.abs(bounds.width - card.clientWidth) <= 1,
            fillsFrame: Math.abs(mediaBounds.width - bounds.width) <= 1 && Math.abs(mediaBounds.height - bounds.height) <= 1,
            ratio: Math.round(100 * bounds.width / bounds.height) / 100,
            fit: getComputedStyle(media).objectFit,
        };
    }, mediaSelector)).toEqual({
        fillsCard: true, fillsFrame: true, ratio: Math.round(ratio * 100) / 100, fit: 'cover',
    });
}
const env = {
    ...process.env, APP_ENV: 'testing', APP_KEY: 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
    APP_URL: origin, DB_CONNECTION: 'sqlite', DB_DATABASE: database, AD_BUILDER_TEST_DIR: scratch,
    BROADCAST_CONNECTION: 'null', CACHE_STORE: 'array', SESSION_DRIVER: 'file', QUEUE_CONNECTION: 'sync',
    ...(process.env.CAMPAIGN_FUNDING_ONLY ? { ADS_CAMPAIGN_FIXED_VIEW_ENABLED: 'true', ADS_CAMPAIGN_PARTIAL_FUNDING: 'true' } : {}),
    ...(process.env.CAMPAIGN_RELEVANCE_ONLY ? { ADS_CAMPAIGN_RELEVANCE_SIGNALS: 'true' } : {}),
    MAIL_MAILER: 'array', BACKUP_EMAIL: 'tests@example.test', MAIL_FROM_ADDRESS: 'tests@example.test',
};
execFileSync('php', ['tests/browser/ad-builder-setup.php'], { env, stdio: 'inherit' });
let videoChecksAvailable = false;
try {
    for (const [size, fixture] of [['320x180', videoFixture], ['180x320', portraitVideoFixture]]) {
        execFileSync(ffmpeg, ['-hide_banner', '-loglevel', 'error', '-f', 'lavfi', '-i', `testsrc2=size=${size}:rate=12`,
            '-t', '2', '-c:v', 'libx264', '-threads', '1', '-pix_fmt', 'yuv420p', '-movflags', '+faststart', fixture], { stdio: 'ignore' });
    }
    execFileSync(ffprobe, ['-version'], { stdio: 'ignore' });
    videoChecksAvailable = true;
} catch (error) {
    if (process.env.CI || process.env.AD_TEST_FFMPEG || process.env.AD_TEST_FFPROBE) throw error;
}
const server = spawn('php', [
    '-d', 'memory_limit=512M', '-d', 'opcache.enable_cli=0', '-d', 'display_errors=stderr',
    '-d', 'log_errors=1', '-d', 'error_log=/dev/stderr',
    '-S', '127.0.0.1:' + port, '-t', path.resolve('public'), path.resolve('tests/browser/ad-builder-router.php'),
], { env, stdio: ['ignore', 'ignore', 'pipe'] });
let serverOutput = '';
server.stderr.on('data', output => { serverOutput += output; });
let browser;

try {
    let serverReady = false;
    const startupDeadline = Date.now() + 15_000;
    while (Date.now() < startupDeadline && server.exitCode === null && server.signalCode === null) {
        try {
            if ((await fetch(origin + '/up', { signal: AbortSignal.timeout(3_000) })).ok) {
                serverReady = true;
                break;
            }
        } catch {}
        await new Promise(resolve => setTimeout(resolve, 100));
    }
    assert.equal(serverReady, true, 'PHP fixture server did not return a healthy response at startup');
    browser = await chromium.launch({ executablePath: process.env.AD_TEST_CHROMIUM || undefined });
    if (process.env.CAMPAIGN_RELEVANCE_ONLY) {
        for (const [label, device] of [['Desktop', {}], ['Mobile', {
            viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true,
            userAgent: 'Mozilla/5.0 (Linux; Android 14; Pixel 7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Mobile Safari/537.36',
        }]]) {
            const page = await browser.newPage(device);
            const requests = [];
            page.on('request', request => {
                if (new URL(request.url()).pathname === '/api/explore/search-intent') requests.push(request.postDataJSON());
            });
            await page.goto(origin + '/__ad-builder/start?entry=campaign-relevance');
            const search = page.getByPlaceholder('Search', { exact: true }).last();
            await search.fill('সস্তা cPanel hosting');
            const refreshButton = page.getByRole('button', { name: 'Refresh Explore posts' });
            if (label === 'Mobile') await expect(refreshButton).toHaveCount(0);
            else await expect(refreshButton).toBeVisible();
            assert.equal(requests.length, 0);
            const result = page.waitForResponse(response => new URL(response.url()).pathname === '/api/explore/search-intent');
            await search.press('Enter');
            assert.equal((await result).status(), 204);
            assert.deepEqual(requests, [{ query: 'সস্তা cPanel hosting' }]);
            await page.close();
            console.log(`${label} Explore: search intent submitted once on Enter`);
        }
    }
    if (process.env.CAMPAIGN_FUNDING_ONLY) {
        const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
        await page.goto(origin + '/__ad-builder/start?entry=campaign-funding');
        await page.getByRole('button', { name: 'More actions for Partial funding fixture' }).click();
        await page.getByRole('dialog').getByRole('button', { name: 'Resume', exact: true }).click();
        await expect(page.getByRole('region', { name: 'Campaign funding and delivery' }).getByText('Your campaign is paused because there are not enough funds.', { exact: true })).toBeVisible();
        await expect(page.getByText('Additional funds needed')).toContainText('$0.02');

        await page.getByRole('link', { name: 'Add funds', exact: true }).click();
        await expect(page).toHaveURL(/\/wallet\?action=deposit&campaign_id=\d+/);
        const dialog = page.getByRole('dialog');
        await expect(dialog.getByRole('radio', { name: 'Stripe' })).toBeChecked();
        await expect(dialog.getByRole('spinbutton')).toHaveValue('1');
        await page.route('**/api/wallet/deposit', async route => {
            const deposit = route.request().postDataJSON();
            assert.equal(Number(deposit.amount), 1);
            assert.equal(deposit.provider, 'stripe');
            assert.equal(deposit.campaign_id, new URL(page.url()).searchParams.get('campaign_id'));
            await route.fulfill({ json: { data: { is_hosted_checkout: true, checkout_url: origin + '/up' } } });
        });
        await dialog.getByRole('button', { name: 'Continue' }).click();
        await expect(page).toHaveURL(origin + '/up');
        console.log('Campaign funding: list Resume, insufficient balance, and $1 Stripe checkout handoff passed');
    }
    if (!process.env.CAMPAIGN_FUNDING_ONLY && !process.env.CAMPAIGN_RELEVANCE_ONLY) {
    if (!process.env.CAMPAIGN_BATCH_ONLY && !process.env.CAMPAIGN_SKIP_ADMIN) {
        const admin = await browser.newPage({ viewport: { width: 1440, height: 900 } });
        await admin.goto(origin + '/__ad-builder/start?entry=admin&kind=vertical&theme=dark');
        await expect(admin).toHaveURL(/\/admin\/ads\/show\/\d+/);
        const frame = admin.locator('zulors-ad-preview .ad-preview-card.is-feed .content-image-frame');
        await expect.poll(() => frame.locator('img').last().evaluate(image => image.naturalWidth)).toBeGreaterThan(0);
        await expectFullWidthFeedMedia(frame, 'img', 360 / 640);
        await admin.close();
    }

    if (!process.env.CAMPAIGN_BATCH_ONLY && !process.env.CAMPAIGN_SKIP_ADMIN_BULK) {
        const bulk = await browser.newPage({ viewport: { width: 1440, height: 900 } });
        let pendingRequests = 0;
        await bulk.route('**/admin/ads/pending-count', async route => {
            pendingRequests++;
            await route.fulfill({ json: { count: 99 } });
        });
        await bulk.goto(origin + '/__ad-builder/start?entry=admin-bulk');
        const rows = bulk.getByRole('list', { name: 'Pending Approval' }).getByRole('listitem');
        const all = bulk.getByRole('checkbox', { name: 'Select all on this page' });
        const approve = bulk.getByRole('button', { name: /Approve selected/ });
        await expect(rows).toHaveCount(6);
        await expect(approve).toBeDisabled();
        await bulk.goto(origin + '/admin/ads?type=in_review&search=Bulk');
        await expect(rows).toHaveCount(10);
        await all.check();
        await expect(approve).toHaveText('Approve selected (10)');
        await bulk.locator('a[href*="page=2"]').first().click();
        await expect(rows).toHaveCount(1);
        await expect(approve).toBeDisabled();
        await bulk.goto(origin + '/admin/ads?type=in_review&search=Bulk%20selection%20fixture');
        await all.check();
        await expect(approve).toHaveText('Approve selected (6)');
        const deferred = rows.filter({ hasText: 'Bulk selection fixture 3' });
        await deferred.getByRole('checkbox').press('Space');
        await expect(deferred.getByRole('checkbox')).not.toBeChecked();
        await expect.poll(() => all.evaluate(input => input.indeterminate)).toBe(true);
        await approve.click();
        const confirmation = bulk.getByRole('dialog', { name: 'Confirm campaign approval' });
        await expect(confirmation).toContainText('Selected campaigns 5');
        await confirmation.getByRole('button', { name: 'Cancel' }).click();
        await expect(confirmation).not.toBeVisible();
        await expect(approve).toHaveText('Approve selected (5)');
        await bulk.evaluate(() => {
            document.activeElement.blur();
            window.dispatchEvent(new Event('campaign:review-changed'));
        });
        await expect.poll(() => pendingRequests).toBeGreaterThan(0);
        await expect(bulk.locator('[data-campaign-pending-count]')).toContainText('99');
        await expect(approve).toHaveText('Approve selected (5)');
        await bulk.unroute('**/admin/ads/pending-count');
        await approve.click();
        await confirmation.getByRole('button', { name: 'Confirm approval' }).click();
        await expect(bulk.getByRole('status', { name: 'Bulk approval results' })).toContainText('5 active');
        await expect(rows).toHaveCount(1);
        await expect(deferred.getByRole('link', { name: 'Review' })).toBeVisible();
        await expect(approve).toBeDisabled();

        await bulk.goto(origin + '/admin/ads?type=in_review&search=Bulk&page=1');
        await expect(rows).toHaveCount(6);
        await all.check();
        await bulk.goto(origin + '/admin/ads?type=in_review&search=Bulk%20pagination%20fixture');
        await expect(rows).toHaveCount(5);
        await expect(approve).toBeDisabled();

        const otherAdmin = await browser.newPage();
        await otherAdmin.goto(origin + '/__ad-builder/start?entry=admin&kind=vertical');
        const pendingUrl = origin + '/admin/ads?type=in_review&search=Bulk%20selection%20fixture';
        await Promise.all([bulk.goto(pendingUrl), otherAdmin.goto(pendingUrl)]);
        async function buildApprovalRequest(page) {
            await page.getByRole('checkbox', { name: 'Select all on this page' }).check();
            return page.locator('[data-campaign-bulk-approval]').evaluate(form => Object.fromEntries(new FormData(form)));
        }
        const [firstForm, secondForm] = await Promise.all([buildApprovalRequest(bulk), buildApprovalRequest(otherAdmin)]);
        const decisions = await Promise.all([
            bulk.request.post(origin + '/admin/ads/bulk-approve', { form: firstForm }),
            otherAdmin.request.post(origin + '/admin/ads/bulk-approve', { form: secondForm }),
        ]);
        const outcomes = await Promise.all(decisions.map(response => response.text()));
        assert.equal(outcomes.filter(html => html.includes('1 active · 0 scheduled')).length, 1);
        assert.equal(outcomes.filter(html => html.includes('1 skipped · 0 failed')).length, 1);
        await otherAdmin.close();
        await bulk.close();
        console.log('Admin bulk campaign approval: selection, keyboard, cancel, refresh, filters, pagination and competing requests passed');
    }
    const campaignViewports = process.env.CAMPAIGN_TEST_WIDTH
        ? [{ width: Number(process.env.CAMPAIGN_TEST_WIDTH), height: Number(process.env.CAMPAIGN_TEST_HEIGHT) || 900 }]
        : [
            { width: 320, height: 568 },
            { width: 390, height: 844 },
            { width: 430, height: 932 },
            { width: 768, height: 1024 },
            { width: 932, height: 430 },
            { width: 1440, height: 900 },
        ];
    for (const { width, height } of process.env.CAMPAIGN_BATCH_ONLY ? [] : campaignViewports) {
        const context = await browser.newContext({ viewport: { width, height }, hasTouch: width < 768 });
        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', error => { if (error.message !== 'WebSocket closed without opened.') { errors.push(error.message); console.error(error.stack || error.message); } });
        const builder = page.locator('[data-ad-builder]');
        const section = number => builder.locator('[data-ad-step="' + number + '"]');
        const nav = builder.getByRole('navigation', { name: 'Campaign sections' });
        const steps = ['Campaign information', 'Creative', 'Content & CTA', 'Audience & budget', 'Schedule & duration', 'Review & preview'];
        const openStep = async number => {
            const button = nav.getByRole('button', { name: steps[number - 1], exact: true });
            await button.click();
            await expect(button).toHaveAttribute('aria-current', 'location');
            await expect(section(number)).toBeVisible();
        };
        const documents = [];
        const adEvents = [];
        page.on('request', request => {
            if (request.resourceType() === 'document') documents.push(request.url());
            if (/\/api\/(?:ads|.*messenger|.*wallet)\//.test(new URL(request.url()).pathname)) adEvents.push(request.url());
        });
        const defaultsContext = await browser.newContext({ viewport: { width, height }, hasTouch: width < 768 });
        const defaultsPage = await defaultsContext.newPage();
        await defaultsPage.goto(origin + '/__ad-builder/start?entry=create&kind=empty', { waitUntil: 'domcontentloaded' });
        const defaultsBuilder = defaultsPage.locator('[data-ad-builder]');
        const defaultsStep = defaultsBuilder.locator('[data-ad-step="1"]');
        const defaultsPlacements = defaultsStep.getByRole('group', { name: 'Placements *', exact: true });
        const defaultsFeed = defaultsPlacements.getByRole('checkbox', { name: 'Feed', exact: true });
        const defaultsReels = defaultsPlacements.getByRole('checkbox', { name: 'Reels', exact: true });
        const defaultsSidebar = defaultsPlacements.getByRole('checkbox', { name: 'Sidebar', exact: true });
        await expect(defaultsStep).toBeVisible();
        await expect(defaultsFeed).toBeChecked();
        await expect(defaultsReels).toBeChecked();
        await expect(defaultsSidebar).toBeChecked();
        await expect(defaultsStep.getByRole('button', { name: 'Use goal template', exact: true })).toHaveCount(0);
        await expect(defaultsPlacements.getByRole('button', { name: 'Add recommended placements', exact: true })).toHaveCount(0);
        const defaultGridMetrics = await defaultsPlacements.locator('.ad-placement-options').evaluate(grid => ({
            columns: getComputedStyle(grid).gridTemplateColumns.split(' ').length,
            template: getComputedStyle(grid).gridTemplateColumns,
            display: getComputedStyle(grid).display,
            width: grid.getBoundingClientRect().width,
            viewport: window.innerWidth,
            mobileQuery: matchMedia('(max-width: 767px)').matches,
        }));
        assert.equal(defaultGridMetrics.columns, width < 351 ? 1 : width < 768 ? 2 : 3, 'Default placement grid is compact at ' + width + 'px: ' + JSON.stringify(defaultGridMetrics));
        await defaultsReels.uncheck();
        await expect(defaultsBuilder.locator('zulors-ad-preview').getByRole('tab', { name: 'Reels', exact: true })).toHaveCount(0);
        await defaultsReels.check();
        await expect(defaultsReels).toBeChecked();
        await defaultsContext.close();

        const [imageKind, imageRatio] = imageFixtures[width] || imageFixtures[390];
        await page.goto(origin + '/__ad-builder/start?entry=edit&kind=' + imageKind + '&theme=' + (width === 390 ? 'dark' : 'light'), { waitUntil: 'domcontentloaded' });
        const editUrl = page.url();
        await expect(section(6)).toBeVisible();
        if (width < 1024) await openPlacementPreview(builder);
        await expect(builder.getByRole('tab', { name: 'Feed', exact: true })).toBeVisible();
        const imageFrame = builder.locator('zulors-ad-preview .ad-preview-card.is-feed .content-image-frame');
        await expect.poll(() => imageFrame.locator('img').last().evaluate(image => image.naturalWidth)).toBeGreaterThan(0);
        await expectFullWidthFeedMedia(imageFrame, 'img', imageRatio);
        if (width < 1024) await closePlacementPreview(builder);

        if (width === 1440) {
            const second = await context.newPage();
            await second.goto(editUrl, { waitUntil: 'domcontentloaded' });
            await expect(second.locator('[data-ad-step="6"]')).toBeVisible();
            const name = builder.getByLabel('Campaign name', { exact: true });
            await name.press('ControlOrMeta+a');
            await name.pressSequentially('Newest server save');
            await expect.poll(() => name.evaluate(input => window.Alpine.$data(input).$wire.campaignName)).toBe('Newest server save');
            await expect(builder.getByRole('status').filter({ hasText: 'Unsaved changes' })).toBeVisible();
            // Autosave may begin while Playwright is resolving the manual-save
            // locator. A clean draft intentionally disables Save Draft, so
            // wait for the save outcome instead of clicking through that state.
            await expect(builder.getByRole('status').filter({ hasText: 'Saved ·' })).toBeVisible();
            const conflictingName = second.getByLabel('Campaign name', { exact: true });
            await conflictingName.press('ControlOrMeta+a');
            await conflictingName.pressSequentially('Preserved conflicting draft');
            // The second tab has an older version. Its autosave must surface
            // the version conflict and offer the explicit save-as-new action.
            await expect(second.getByRole('button', { name: 'Save as new draft' })).toBeVisible();
            await second.getByRole('button', { name: 'Save as new draft' }).click();
            await expect(second).not.toHaveURL(editUrl);
            await expect(second.getByLabel('Campaign name', { exact: true })).toHaveValue('Preserved conflicting draft');
            await expect(second.locator('[data-ad-step="6"]')).toBeVisible();
            await second.close();
            await name.fill('Independent ' + width);
        }
        const baselineDocuments = documents.length;
        for (let number = 1; number <= 6; number++) {
            await openStep(number);
            await expect(builder.locator('.ad-sections > [data-ad-step]:visible')).toHaveCount(1);
        }
        await openStep(1);
        await expect(section(1)).toContainText('Ad source');
        const placementOptions = section(1).getByRole('group', { name: 'Placements *', exact: true });
        const feedChoice = placementOptions.getByRole('checkbox', { name: 'Feed', exact: true });
        const reelsChoice = placementOptions.getByRole('checkbox', { name: 'Reels', exact: true });
        const sidebarChoice = placementOptions.getByRole('checkbox', { name: 'Sidebar', exact: true });
        const preview = builder.locator('zulors-ad-preview');
        const feedTab = preview.getByRole('tab', { name: 'Feed', exact: true });
        const reelsTab = preview.getByRole('tab', { name: 'Reels', exact: true });
        const sidebarTab = preview.getByRole('tab', { name: width < 1024 ? 'Mobile Explore Card' : 'Sidebar', exact: true });
        const placementTitles = placementOptions.locator('.ad-placement-title');
        const placementGrid = placementOptions.locator('.ad-placement-options');
        await expect(placementTitles).toHaveCount(3);
        await expect(feedChoice).toBeChecked();
        await expect(reelsChoice).not.toBeChecked();
        await expect(reelsChoice).toBeEnabled();
        await expect(sidebarChoice).toBeChecked();
        await expect(section(1).getByRole('button', { name: 'Use goal template', exact: true })).toHaveCount(0);
        await expect(placementOptions.getByRole('button', { name: 'Add recommended placements', exact: true })).toHaveCount(0);
        const placementColumns = await placementGrid.evaluate(grid => getComputedStyle(grid).gridTemplateColumns.split(' ').length);
        assert.equal(placementColumns, width < 351 ? 1 : width < 768 ? 2 : 3, 'Placement cards use a compact responsive grid at ' + width + 'px');
        assert.ok(await placementTitles.evaluateAll(titles => titles.every(title => {
            const range = document.createRange();
            range.selectNodeContents(title);
            return range.getClientRects().length === 1;
        })), 'Placement titles stay on one line at ' + width + 'px');
        await expect(reelsTab).toHaveCount(0);
        if (width < 1024) await openPlacementPreview(builder);
        await expect(feedTab).toHaveAttribute('aria-selected', 'true');
        if (width < 1024) await closePlacementPreview(builder);
        await feedChoice.uncheck();
        if (width < 1024) await openPlacementPreview(builder);
        await expect(sidebarTab).toHaveAttribute('aria-selected', 'true');
        if (width < 1024) await closePlacementPreview(builder);
        await sidebarChoice.uncheck();
        if (width < 1024) await openPlacementPreview(builder);
        await expect(preview.getByRole('tablist')).toHaveCount(0);
        await expect(preview.getByText('Select at least one placement.', { exact: true })).toBeVisible();
        if (width < 1024) await closePlacementPreview(builder);
        if (width <= 430) {
            await openStep(6);
            await section(6).getByRole('button', { name: 'Submit for review', exact: true }).click();
            await expect(feedChoice).toBeFocused();
            await expect(placementOptions.getByRole('alert')).toHaveText('Select at least one placement.');
        }
        await feedChoice.check();
        await sidebarChoice.check();
        await expect(feedChoice).toBeChecked();
        await expect(reelsChoice).not.toBeChecked();
        await expect(reelsChoice).toBeEnabled();
        await expect(sidebarChoice).toBeChecked();
        await section(1).getByRole('button', { name: 'Continue', exact: true }).click();
        await expect(section(2).getByRole('heading', { name: 'Creative', exact: true })).toBeFocused();
        await expect(section(1)).toBeHidden();
        await expect(section(2)).toContainText('Media type');
        await expect(section(2)).not.toContainText(/Add Reels video|Media Library|Reels framing|Turn off Reels/);
        await section(2).getByRole('button', { name: 'Back', exact: true }).click();
        await expect(section(1)).toBeVisible();
        await openStep(3);
        await expect(section(3).getByLabel('Ad caption *', { exact: true })).toBeVisible();
        await openStep(4);
        await expect(section(4)).not.toContainText('Placements');
        const targetingRow = section(4).locator('.ad-topic-input');
        const targetingLayout = await targetingRow.evaluate(row => {
            const button = row.querySelector('button');
            const bounds = row.getBoundingClientRect();
            const buttonBounds = button.getBoundingClientRect();
            return {
                display: getComputedStyle(row).display,
                width: bounds.width,
                buttonWhiteSpace: getComputedStyle(button).whiteSpace,
                buttonLeftOverflow: bounds.left - buttonBounds.left,
                buttonRightOverflow: buttonBounds.right - bounds.right,
                rowScrollOverflow: row.scrollWidth - row.clientWidth,
                buttonScrollOverflow: button.scrollWidth - button.clientWidth,
            };
        });
        assert.equal(targetingLayout.display, 'grid');
        assert.ok(targetingLayout.width <= 561, 'Detailed targeting stays compact');
        assert.equal(targetingLayout.buttonWhiteSpace, 'nowrap', 'Add button label does not wrap');
        assert.ok(targetingLayout.buttonLeftOverflow <= 1 && targetingLayout.buttonRightOverflow <= 1,
            'Add button remains inside the keyword field row: ' + JSON.stringify(targetingLayout));
        assert.ok(targetingLayout.rowScrollOverflow <= 1 && targetingLayout.buttonScrollOverflow <= 1,
            'Keyword field and Add button content do not overflow: ' + JSON.stringify(targetingLayout));
        await openStep(5);
        await expect(section(5)).toContainText('When to start');
        await openStep(6);
        await expect(section(6)).toContainText('Campaign details');
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1));

        await openStep(1);
        const objective = section(1).locator('#ad-picker-objective');
        const objectiveDialog = builder.getByRole('dialog', { name: 'Objective' });
        await expect(objective).toContainText('Awareness');
        await objective.click();
        await expect(objectiveDialog.getByRole('button', { pressed: true })).toContainText('Awareness');
        for (const goal of ['Traffic', 'Messages', 'Bookings', 'Offers', 'Awareness']) {
            await expect(objectiveDialog.getByRole('button', { name: new RegExp('^' + goal) }).locator('svg').first()).toBeVisible();
        }
        if (width === 320) {
            assert.equal(await page.evaluate(() => window.ZulorsNativeBack.handle()), true);
            await expect(objectiveDialog).toBeHidden();
            await expect(objective).toBeFocused();
            await objective.click();
        }
        await objectiveDialog.getByRole('button', { name: /^Offers/ }).click();
        await expect(objective).toContainText('Offers');
        await expect(objective).toBeFocused();
        await openStep(3);
        await section(3).getByRole('button', { name: 'Use suggested CTA', exact: true }).click();
        await expect(section(3).locator('#ad-picker-cta_type')).toContainText('Get offer');
        await section(3).locator('#ad-picker-cta_type').click();
        await builder.getByRole('dialog', { name: 'Button action (Call to action)' }).getByRole('button', { name: 'No button', exact: true }).click();

        await openStep(6);
        const reviewRows = section(6).locator('.ad-review-rows .ad-review-row');
        await expect(reviewRows).toHaveCount(5);
        await expect(reviewRows.nth(0)).toContainText('Offers');
        await expect(reviewRows.nth(0)).toContainText('Feed');
        await expect(reviewRows.nth(0)).toContainText('Sidebar');
        await expect(reviewRows.nth(3)).not.toContainText(/Feed|Sidebar/);
        await expect(reviewRows.nth(4)).toContainText('After approval and funding');
        await expect(reviewRows.nth(4)).toContainText(/No fixed end|days/);

        await openStep(2);
        await section(2).getByRole('button', { name: 'Continue', exact: true }).click();
        await expect(section(3)).toBeVisible();
        await expect(builder).toHaveAttribute('style', /--ad-section-direction:\s*12px/);
        await section(3).getByRole('button', { name: 'Back', exact: true }).click();
        await expect(section(2)).toBeVisible();
        await expect(builder).toHaveAttribute('style', /--ad-section-direction:\s*-12px/);
        await openStep(6);

        await section(6).getByRole('button', { name: 'Edit Content & CTA' }).click();
        await expect(section(3).getByRole('heading', { name: 'Content & CTA' })).toBeFocused();
        const headline = section(3).locator('[name="formData.title"]');
        await headline.fill('');
        await expect.poll(() => headline.evaluate(input => window.Alpine.$data(input).$wire.formData.title)).toBe('');
        await openStep(6);
        await section(6).getByRole('button', { name: 'Submit for review', exact: true }).click();
        await expect(headline).toBeFocused();
        await expect(section(6)).toBeHidden();
        await expect(builder.locator('.ad-error-summary')).toContainText(/headline|title/i);
        await headline.fill('Campaign preview at ' + width);
        const previewScroll = await page.evaluate(() => window.scrollY);
        if (width < 1024) await openPlacementPreview(builder);
        await builder.getByRole('tab', { name: width < 1024 ? 'Mobile Explore Card' : 'Sidebar', exact: true }).click();
        await expect(builder.locator('zulors-ad-preview')).toContainText('Campaign preview at ' + width);
        await builder.getByRole('tab', { name: 'Feed', exact: true }).click();
        if (width < 1024) {
            await page.keyboard.press('Escape');
            await expect(builder.locator('.ad-review-preview')).toBeHidden();
            await expect(builder.getByRole('button', { name: 'View ad preview', exact: true })).toBeFocused();
            await expect.poll(() => page.evaluate(() => window.scrollY)).toBeCloseTo(previewScroll, 0);
            await expect(headline).toHaveValue('Campaign preview at ' + width);
            await openStep(6);
            await openPlacementPreview(builder);
            await expect(builder.getByRole('tab', { name: 'Feed', exact: true })).toBeVisible();
            await closePlacementPreview(builder);
        }

        const writes = [];
        const watch = request => {
            if (request.method() !== 'GET' && /livewire|\/draft/.test(request.url())) writes.push(request.postData() ?? '');
        };
        page.on('request', watch);
        try {
            for (const name of ['Campaign information', 'Creative', 'Audience & budget', 'Schedule & duration', 'Review & preview']) {
                await nav.getByRole('button', { name, exact: true }).click();
                await expect(nav.getByRole('button', { name, exact: true })).toHaveAttribute('aria-current', 'location');
            }
        } finally {
            page.off('request', watch);
        }
        assert.equal(documents.length, baselineDocuments, 'Section links stay in the current document');
        assert.deepEqual(adEvents, [], 'Preview should not make delivery, wallet, or messaging calls');
        assert.ok(writes.every(payload => payload.includes('saveManualDraft')), 'Section links do not request validation');

        if (width === 390) {
            const draftRoute = /\/livewire[^/]*\/update$/;
            const abortSave = route => route.request().postData()?.includes('saveManualDraft')
                ? route.abort('internetdisconnected') : route.continue();
            await page.route(draftRoute, abortSave);
            const campaignName = builder.getByLabel('Campaign name', { exact: true });
            await campaignName.fill('Keep after failed save');
            await builder.getByRole('button', { name: 'Save Draft', exact: true }).click();
            await expect(builder.getByRole('status').filter({ hasText: 'Could not save' })).toBeVisible();
            await expect(campaignName).toHaveValue('Keep after failed save');
            await page.unroute(draftRoute, abortSave);
            await builder.getByRole('button', { name: 'Retry', exact: true }).click();
            await expect(builder.getByRole('status').filter({ hasText: 'Saved ·' })).toBeVisible();

            const expiredSave = route => route.request().postData()?.includes('saveManualDraft')
                ? route.fulfill({ status: 419, json: { message: 'Session expired' } }) : route.continue();
            await page.route(draftRoute, expiredSave);
            await campaignName.fill('Keep after session expiry');
            await builder.getByRole('button', { name: 'Save Draft', exact: true }).click();
            await expect(builder.getByRole('status').filter({ hasText: 'Your session expired' })).toBeVisible();
            await expect(campaignName).toHaveValue('Keep after session expiry');
            await page.unroute(draftRoute, expiredSave);
            await builder.getByRole('button', { name: 'Retry', exact: true }).click();
            await expect(builder.getByRole('status').filter({ hasText: 'Saved ·' })).toBeVisible();
        }

        await openStep(1);
        await sidebarChoice.uncheck();
        await builder.getByLabel('Campaign name', { exact: true }).fill('Independent ' + width);
        const saveAndExit = builder.getByRole('button', { name: 'Save & Exit', exact: true });
        await saveAndExit.evaluate(button => button.scrollIntoView({ block: 'center' }));
        await saveAndExit.click();
        await expect(page).toHaveURL(/type=draft/);
        const row = page.getByRole('row').filter({ hasText: 'Independent ' + width });
        const more = row.getByRole('button', { name: /More actions/ });
        await expect(row).toBeVisible();
        const rowHeight = (await row.boundingBox()).height;
        await more.click();
        const actions = page.getByRole('dialog', { name: 'Independent ' + width });
        await expect(actions.getByRole('button', { name: 'Duplicate' })).toBeVisible();
        assert.equal((await row.boundingBox()).height, rowHeight, 'Dialog must not resize the campaign row');
        await actions.getByRole('button', { name: 'Rename' }).click();
        await expect(actions.getByLabel('Campaign name')).toBeFocused();
        await page.keyboard.press('Escape');
        await expect(actions).toBeHidden();
        await expect(more).toBeFocused();
        const continueLink = row.getByRole('link', { name: 'Continue', exact: true });
        const draftUrl = new URL(editUrl);
        const draftRoute = url => url.pathname === draftUrl.pathname;
        let releaseDraft;
        const draftGate = new Promise(resolve => { releaseDraft = resolve; });
        let draftRequests = 0;
        const delayedDraft = async route => {
            if (route.request().headers()['x-business-shell'] !== '1') return route.continue();
            draftRequests++;
            await draftGate;
            await route.continue();
        };
        await page.route(draftRoute, delayedDraft);
        await page.waitForFunction(() => history.state?.businessShell);
        const documentsBeforeContinue = documents.length;
        await page.evaluate(() => {
            window.campaignEntryMetrics = [];
            window.addEventListener('business:navigation-metric', event => window.campaignEntryMetrics.push(event.detail));
        });
        try {
            await continueLink.dblclick();
            await expect(page).toHaveURL(editUrl);
            const pending = page.locator('[data-campaign-editor-pending]');
            await expect(pending).toBeVisible();
            await expect(pending.locator('[data-editor-name]')).toHaveText('Independent ' + width);
            await expect(page.locator('.business-ads-page')).toHaveCount(0);
            await expect(builder).toHaveCount(0);
            await expect.poll(() => draftRequests).toBe(1);
            await page.waitForFunction(() => window.campaignEntryMetrics.some(metric => metric.source === 'editor-placeholder'));
            const visible = await page.evaluate(() => window.campaignEntryMetrics.find(metric => metric.source === 'editor-placeholder'));
            assert.ok(visible.editorVisibleMs <= 150, 'Draft editor should appear within 150 ms: ' + JSON.stringify(visible));
            assert.equal(documents.length, documentsBeforeContinue, 'Continue should stay in the current document');
        } finally {
            releaseDraft();
        }
        await expect(page).toHaveURL(editUrl);
        await expect(nav).toBeVisible();
        if (width < 1024) await openPlacementPreview(builder);
        await expect(feedTab).toBeVisible();
        await expect(sidebarTab).toHaveCount(0);
        if (width < 1024) await closePlacementPreview(builder);
        await openStep(1);
        await expect(sidebarChoice).not.toBeChecked();
        await expect(objective).toContainText('Offers');
        await page.unroute(draftRoute, delayedDraft);
        if (width === 390) {
            const draftListUrl = origin + '/business/ads?type=draft';
            await page.goBack();
            await expect(page).toHaveURL(draftListUrl);
            await expect(continueLink).toBeVisible();
            let failures = 0;
            const failureRequests = [];
            const failFirst = route => {
                failures++;
                failureRequests.push(route.request().url());
                return failures === 1
                    ? route.fulfill({ status: 503, body: 'Temporarily unavailable' }) : route.continue();
            };
            await page.route(draftRoute, failFirst);
            await continueLink.click();
            const pending = page.locator('[data-campaign-editor-pending]');
            await expect(pending.getByRole('alert')).toBeVisible();
            await pending.getByRole('button', { name: 'Retry', exact: true }).click();
            await expect(nav).toBeVisible();
            assert.equal(failures, 2, JSON.stringify(failureRequests));
            await page.unroute(draftRoute, failFirst);

            await page.goBack();
            await expect(page).toHaveURL(draftListUrl);
            await expect(continueLink).toBeVisible();
            await page.route(draftRoute, route => route.fulfill({ status: 404 }));
            await continueLink.click();
            await expect(pending.getByRole('alert')).toContainText('no longer available');
            await expect(pending.getByRole('button', { name: 'Retry', exact: true })).toBeHidden();
            await pending.getByRole('link', { name: 'Back to campaigns' }).click();
            await expect(page).toHaveURL(draftListUrl);
            await expect(continueLink).toBeVisible();
            await page.unroute(draftRoute);
            await page.goForward();
            await expect(nav).toBeVisible();
        }

        let releaseCreatePrefetch;
        let createPrefetchReady = false;
        let createRequests = 0;
        let createPrefetchDelivered;
        const createPrefetchGate = new Promise(resolve => { releaseCreatePrefetch = resolve; });
        const createPrefetchPromise = new Promise(resolve => { createPrefetchDelivered = resolve; });
        const holdCreatePrefetch = async route => {
            createRequests++;
            const response = await route.fetch();
            createPrefetchReady = true;
            await createPrefetchGate;
            await route.fulfill({ response });
            createPrefetchDelivered();
        };
        if (width === 1440) await page.route('**/business/ads/create', holdCreatePrefetch);

        await openStep(6);
        await builder.getByRole('button', { name: 'Submit for review', exact: true }).click();
        await expect(builder.getByRole('button', { name: 'Confirm submission' })).toBeVisible();
        await builder.getByRole('button', { name: 'Confirm submission' }).click();
        await expect(page).toHaveURL(origin + '/business/ads');
        await expect.poll(() => page.evaluate(() => history.state?.businessShell)).toBe(true);
        const submittedCampaign = page.getByRole('row').filter({ hasText: 'Independent ' + width });
        await expect(submittedCampaign).toContainText('In Review');
        if (width === 390) {
            const documentsBeforeResults = documents.length;
            await submittedCampaign.getByRole('link', { name: 'View results', exact: true }).click();
            await expect(page).toHaveURL(/\/business\/ads\/\d+\/show/);
            const resultsLayout = await page.locator('.business-ad-results-shell > .flex').evaluate(element => {
                const [main, sidebar] = element.children;
                const mainBounds = main.getBoundingClientRect();
                const sidebarBounds = sidebar.getBoundingClientRect();
                const metrics = main.querySelector('#campaign-spend > .flex');

                return {
                    viewportWidth: innerWidth,
                    documentWidth: document.documentElement.scrollWidth,
                    columns: getComputedStyle(element).gridTemplateColumns.trim().split(/\s+/).length,
                    mainRight: mainBounds.right,
                    sidebarTop: sidebarBounds.top,
                    mainBottom: mainBounds.bottom,
                    metricsWidth: metrics.clientWidth,
                    metricsScrollWidth: metrics.scrollWidth,
                };
            });
            assert.ok(resultsLayout.documentWidth <= resultsLayout.viewportWidth + 1,
                'Campaign results fit the phone viewport: ' + JSON.stringify(resultsLayout));
            assert.equal(resultsLayout.columns, 1, 'Campaign results stack their details and preview on mobile');
            assert.ok(resultsLayout.mainRight <= resultsLayout.viewportWidth + 1, 'Campaign details fit the viewport');
            assert.ok(resultsLayout.metricsScrollWidth <= resultsLayout.metricsWidth + 1,
                'Campaign metrics fit their grid: ' + JSON.stringify(resultsLayout));
            assert.ok(resultsLayout.sidebarTop >= resultsLayout.mainBottom - 1, 'The campaign preview follows results on mobile');
            await page.goBack();
            await expect(page).toHaveURL(origin + '/business/ads');
            await expect(submittedCampaign).toBeVisible();
            assert.equal(documents.length, documentsBeforeResults, 'Campaign results and back navigation use the business shell');
        }
        const campaignArt = submittedCampaign.locator('.campaign-label > .campaign-art');
        await expect(campaignArt).toBeVisible();
        await expect(campaignArt.locator('svg')).toBeVisible();
        await expect.poll(() => campaignArt.evaluate(art => {
            const icon = art.querySelector('svg')?.getBoundingClientRect();
            const box = art.getBoundingClientRect();
            return { width: box.width, height: box.height, iconWidth: icon?.width, iconHeight: icon?.height };
        }), { message: 'Campaign placeholder icons stay contained in their thumbnail frame' })
            .toEqual({ width: 44, height: 44, iconWidth: 20, iconHeight: 20 });
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth) <= 1,
            'Campaign list does not overflow the device viewport');
        const documentsBeforeCampaignFilters = documents.length;
        const campaignTabs = page.locator('.business-ads-tabs');
        for (const [label, type, populated] of [
            ['All Campaigns', 'all', true],
            ['Active', 'active', false],
            ['Drafts', 'draft', width === 1440],
            ['In Review', 'review', true],
            ['Archived', 'archived', false],
        ]) {
            const tab = campaignTabs.getByRole('link', { name: new RegExp('^' + label) });
            await tab.click();
            await expect(page).toHaveURL(new RegExp('type=' + type));
            await expect(tab).toHaveAttribute('aria-current', 'page');
            if (populated) await expect(page.locator('.campaign-table')).toBeVisible();
            else await expect(page.locator('.business-ads-empty')).toBeVisible();
        }
        await campaignTabs.getByRole('link', { name: /^All Campaigns/ }).click();
        await expect(page).toHaveURL(/type=all/);
        assert.equal(documents.length, documentsBeforeCampaignFilters,
            'Campaign status tabs should use shell navigation: ' + JSON.stringify(documents.slice(documentsBeforeCampaignFilters)));
        await expect(page.locator('[data-business-refresh-region]')).not.toHaveAttribute('aria-busy', 'true');
        const campaignSearch = page.locator('.campaign-search');
        await campaignSearch.getByRole('searchbox', { name: 'Campaign name or ID' }).fill('Independent ' + width);
        await campaignSearch.getByRole('button', { name: 'Search', exact: true }).click();
        await expect(page).toHaveURL(/type=all.*q=Independent/);
        await expect(page.getByRole('row').filter({ hasText: 'Independent ' + width })).toBeVisible();
        await campaignTabs.getByRole('link', { name: /^Active/ }).click();
        await expect.poll(() => new URL(page.url()).searchParams.get('type')).toBe('active');
        await expect.poll(() => new URL(page.url()).searchParams.get('q')).toBe('Independent ' + width);
        await campaignTabs.getByRole('link', { name: /^All Campaigns/ }).click();
        await expect.poll(() => new URL(page.url()).searchParams.get('type')).toBe('all');
        await expect(page.locator('[data-business-refresh-region]')).not.toHaveAttribute('aria-busy', 'true');

        const moreStatuses = page.locator('[data-campaign-status-trigger]');
        await moreStatuses.focus();
        await page.keyboard.press('Enter');
        const statusDialog = page.getByRole('dialog', { name: 'More statuses' });
        await expect(statusDialog).toBeVisible();
        const scheduled = statusDialog.getByRole('link', { name: /^Scheduled/ });
        await expect(scheduled).toBeFocused();
        await page.keyboard.press('Tab');
        await expect(statusDialog.getByRole('link', { name: /^Paused/ })).toBeFocused();
        assert.equal(await statusDialog.evaluate(element => element.matches(':modal')), width < 681,
            'Status options should be a desktop popover and a modal sheet on mobile');
        await page.keyboard.press('Shift+Tab');
        await page.keyboard.press('Enter');
        await expect.poll(() => new URL(page.url()).searchParams.get('type')).toBe('scheduled');
        await expect.poll(() => new URL(page.url()).searchParams.get('q')).toBe('Independent ' + width);
        await expect(page.getByRole('button', { name: 'More statuses: Scheduled' })).toHaveAttribute('aria-expanded', 'false');
        await expect(moreStatuses).toBeFocused();
        assert.equal(documents.length, documentsBeforeCampaignFilters, 'Secondary filters should use shell navigation');

        await page.evaluate(() => history.back());
        await expect.poll(() => new URL(page.url()).searchParams.get('type')).toBe('all');
        await expect(page.getByRole('row').filter({ hasText: 'Independent ' + width })).toBeVisible();
        await page.goForward();
        await expect(moreStatuses).toHaveAttribute('aria-label', 'More statuses: Scheduled');
        for (const [label, type] of [
            ['Paused', 'paused'],
            ['Completed', 'completed'],
            ['Needs attention', 'attention'],
            ['Recently deleted', 'deleted'],
        ]) {
            await moreStatuses.click();
            await expect(statusDialog).toBeVisible();
            await statusDialog.locator('.campaign-status-option').filter({ hasText: label }).click();
            await expect.poll(() => new URL(page.url()).searchParams.get('type')).toBe(type);
            await expect.poll(() => new URL(page.url()).searchParams.get('q')).toBe('Independent ' + width);
            await expect(moreStatuses).toHaveAttribute('aria-label', 'More statuses: ' + label);
            await expect(moreStatuses).toHaveAttribute('aria-expanded', 'false');
            await expect(page.locator('.campaign-status').filter({ hasText: label })).toHaveCount(0);
            await expect(page.locator('.business-ads-empty')).toBeVisible();
        }
        await moreStatuses.click();
        await expect(statusDialog).toBeVisible();
        await expect(statusDialog.getByRole('link', { name: /^Recently deleted/ })).toHaveAttribute('aria-current', 'page');
        await expect(statusDialog.locator('.campaign-status-check')).toHaveCount(1);
        const dialogBounds = await statusDialog.boundingBox();
        await page.mouse.click(8, Math.max(8, dialogBounds.y - 12));
        await expect(moreStatuses).toHaveAttribute('aria-expanded', 'false');
        await moreStatuses.click();
        await expect(statusDialog).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(moreStatuses).toHaveAttribute('aria-expanded', 'false');
        await expect(moreStatuses).toBeFocused();
        await page.getByRole('link', { name: 'Clear search', exact: true }).click();
        await expect(page).toHaveURL(origin + '/business/ads?type=deleted');
        await expect(campaignSearch.getByRole('searchbox', { name: 'Campaign name or ID' })).toHaveValue('');
        await campaignTabs.getByRole('link', { name: /^All Campaigns/ }).click();
        await expect(page).toHaveURL(/type=all/);
        await expect(page.locator('[data-business-refresh-region]')).not.toHaveAttribute('aria-busy', 'true');
        await expect(campaignSearch.locator('[name="type"]')).toHaveValue('all');
        await campaignSearch.getByRole('searchbox', { name: 'Campaign name or ID' }).fill('');
        await campaignSearch.getByRole('button', { name: 'Search', exact: true }).click();
        await expect(page).toHaveURL(origin + '/business/ads?type=all');
        assert.equal(documents.length, documentsBeforeCampaignFilters, 'Campaign search and filters should not reload the document');
        if (width === 1440) {
            await expect.poll(() => createPrefetchReady, { timeout: 15_000 }).toBe(true);
            let releaseRefresh;
            let refreshReady = false;
            let refreshDelivered;
            const refreshGate = new Promise(resolve => { releaseRefresh = resolve; });
            const delivered = new Promise(resolve => { refreshDelivered = resolve; });
            const holdRefresh = async route => {
                if (route.request().headers()['x-business-instant-refresh'] !== 'event') return route.continue();
                const response = await route.fetch({ maxRedirects: 0 });
                refreshReady = true;
                await refreshGate;
                await route.fulfill({ response });
                refreshDelivered();
            };
            const campaignListRoute = /\/business\/ads(?:\?.*)?$/;
            await page.route(campaignListRoute, holdRefresh);
            await expect.poll(async () => {
                if (!refreshReady) await page.evaluate(() => window.dispatchEvent(new Event('business:refresh')));
                return refreshReady;
            }, { timeout: 10_000 }).toBe(true);
            try {
                const documentsBeforeCreate = documents.length;
                const createButton = page.locator('[data-campaign-create]:visible').first();
                await createButton.click();
                await expect(page).toHaveURL(origin + '/business/ads/create');
                await expect(page.locator('[data-campaign-editor-pending]')).toBeVisible();
                await expect(page.locator('.business-ads-page')).toHaveCount(0);
                assert.equal(documents.length, documentsBeforeCreate, 'Create campaign should not reload the document');
                releaseCreatePrefetch();
                await createPrefetchPromise;
                await expect(section(1)).toBeVisible();
                assert.equal(createRequests, 1, 'Opening Create should join its in-flight prefetch');
            } finally {
                releaseCreatePrefetch();
                if (createPrefetchReady) await createPrefetchPromise;
                releaseRefresh();
                await delivered;
                await page.unroute(campaignListRoute, holdRefresh);
                await page.unroute('**/business/ads/create', holdCreatePrefetch);
            }
            await expect(page).toHaveURL(origin + '/business/ads/create');
            await expect(section(1)).toBeVisible();
            await expect(section(6)).toBeHidden();
            await expect(builder.getByLabel('Campaign name', { exact: true })).toHaveValue('');
            // Give any unintended autosave a chance to run before editing the blank form.
            await new Promise(resolve => setTimeout(resolve, 1100));
            await expect(page).toHaveURL(origin + '/business/ads/create');
            await builder.getByLabel('Campaign name', { exact: true }).fill('Fresh campaign with image');
            await openStep(2);
            const image = section(2).locator('#ad-file-creative');
            await image.setInputFiles(path.join(scratch, 'public', 'portrait.png'));
            await expect(builder.locator('zulors-ad-preview [role="tabpanel"] img[src^="blob:"]:not([aria-hidden="true"]):visible')).toBeVisible();
            await openStep(3);
            const other = await context.newPage();
            await other.goto(origin + '/business/ads?type=draft');
            await section(3).locator('[name="formData.title"]').fill('Fresh campaign with image');
            await expect(page).toHaveURL(/\/business\/ads\/\d+\/edit/);
            await expect(builder.getByRole('status').filter({ hasText: 'Saved ·' })).toBeVisible();
            await page.reload();
            await openStep(3);
            await expect(builder.locator('zulors-ad-preview img:visible').first()).toBeVisible();
            const draftRow = other.getByRole('row').filter({ hasText: 'Fresh campaign with image' });
            await other.reload({ waitUntil: 'commit' });
            await expect(draftRow).toBeVisible({ timeout: 30_000 });
            const draftTab = other.getByRole('link', { name: /^Drafts/ });
            const draftCountBadge = draftTab.locator('[data-campaign-count-for="draft"]');
            const draftCount = Number(await draftCountBadge.innerText());
            await draftRow.getByRole('button', { name: /More actions/ }).click();
            const draftMenu = other.getByRole('dialog', { name: 'Fresh campaign with image' });
            const deleteOption = draftMenu.locator('.campaign-dialog-options').getByRole('button', { name: 'Delete', exact: true });
            const confirmation = draftMenu.locator('form').filter({ hasText: 'Move this campaign draft to Recently deleted?' });
            await deleteOption.click();
            await confirmation.getByRole('button', { name: 'Cancel', exact: true }).click();
            await expect(draftRow).toBeVisible();
            await expect(confirmation).toBeHidden();
            await deleteOption.click();
            await confirmation.getByRole('button', { name: 'Delete', exact: true }).click();
            await expect(draftRow).toHaveCount(0);
            await expect(draftCountBadge).toHaveText(String(draftCount - 1));
            await expect(other).toHaveURL(/type=draft/);
            await other.goto(origin + '/business/ads?type=deleted', { waitUntil: 'domcontentloaded' });
            const [restore] = await Promise.all([
                other.waitForResponse(response => response.request().method() === 'POST' && new URL(response.url()).pathname.endsWith('/restore-draft')),
                draftRow.getByRole('button', { name: 'Restore', exact: true }).click(),
            ]);
            assert.ok(restore.ok() || restore.status() === 302, 'Restore request returned HTTP ' + restore.status());
            await expect(draftRow).toHaveCount(0);
            await expect(draftCountBadge).toHaveText(String(draftCount));
            await expect(other).toHaveURL(/type=deleted/);
            await other.close();
        }
        assert.deepEqual(errors, []);
        console.log(width + 'px: local navigation, draft saves, popup, resume and submission passed');
        await context.close();
    }
    if (!process.env.CAMPAIGN_BATCH_ONLY) {
        for (const theme of ['light', 'dark']) {
            for (const width of [320, 390, 768, 1440]) {
                const page = await browser.newPage({ viewport: { width, height: 900 } });
                await page.goto(origin + '/__ad-builder/start?entry=campaign-list&theme=' + theme);
                await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
                const list = page.locator('.business-ads-page');
                const empty = list.locator('.business-ads-empty');
                await expect(empty).toContainText('No campaigns found');
                await expect(empty.getByRole('link', { name: 'Create campaign' }).locator('svg')).toBeVisible();
                const selected = list.locator('.campaign-filter-tab[aria-current]');
                await expect(selected).toHaveCSS('background-color', theme === 'dark' ? 'rgb(48, 49, 53)' : 'rgb(237, 237, 238)');
                await expect(selected).toHaveCSS('box-shadow', 'none');
                await expect(list.locator('.campaign-filter-tab svg')).toHaveCount(5);
                await expect.poll(async () => (await empty.boundingBox())?.height ?? Infinity).toBeLessThan(240);
                assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), `${theme} Campaigns layout fits ${width}px`);
                assert.ok(await list.locator('.campaign-filter-label').evaluateAll(labels => labels.every(label => label.scrollWidth <= label.clientWidth + 1)), 'Filter labels fit their controls');
                await page.close();
            }
        }
        console.log('Campaigns layout: empty state, filter icons and both themes at 320, 390, 768 and 1440px passed');
    }
    const context = await browser.newContext({ viewport: { width: 390, height: 900 },
        extraHTTPHeaders: { 'X-Campaign-Browser-Fixture': 'creative-batch' } });
    const page = await context.newPage();
    const errors = [];
    const adEvents = [];
    page.on('pageerror', error => { if (error.message !== 'WebSocket closed without opened.') errors.push(error.stack || error.message); });
    page.on('request', request => {
        if (/\/api\/(?:ads|.*messenger|.*wallet)\//.test(new URL(request.url()).pathname)) adEvents.push(request.url());
    });
    let holdFirst = true;
    let releaseTransfer;
    const gate = new Promise(resolve => { releaseTransfer = resolve; });
    await page.route('https://r2-campaign-fixture.example.test/**', async route => {
        const headers = { 'access-control-allow-origin': origin, 'access-control-allow-methods': 'PUT, OPTIONS',
            'access-control-allow-headers': '*', 'access-control-expose-headers': 'ETag', ETag: '"fixture-part"' };
        if (route.request().method() === 'OPTIONS') return route.fulfill({ status: 204, headers });
        if (holdFirst) {
            holdFirst = false;
            await gate;
        }
        const target = new URL(route.request().url()).pathname.slice(1);
        assert.match(target, /^fixture-upload-[a-f0-9-]{36}$/);
        await writeFile(path.join(scratch, 'local', target), route.request().postDataBuffer());
        await route.fulfill({ status: 200, headers }).catch(() => {});
    });
    await page.goto(origin + '/__ad-builder/start?entry=edit', { waitUntil: 'domcontentloaded' });
    const builder = page.locator('[data-ad-builder]');
    await builder.getByRole('navigation', { name: 'Campaign sections' }).getByRole('button', { name: 'Creative', exact: true }).click();
    const list = builder.locator('.ad-campaign-creative-list');
    const photos = builder.locator('#ad-file-creative');
    await expect(builder.getByLabel('Add images', { exact: true })).toHaveAttribute('multiple', '');
    await expect(builder.getByLabel('Add videos', { exact: true })).toHaveAttribute('multiple', '');
    await expect(builder.locator('[data-ad-step="2"]')).not.toContainText(/Add Reels video|Media Library|Reels framing|Turn off Reels/);
    await photos.setInputFiles([path.join(scratch, 'public', 'landscape.png'), path.join(scratch, 'public', 'vertical.png')]);
    await expect(list.locator('li')).toHaveCount(3);
    await expect(list.getByText('Uploading', { exact: true }).first()).toBeVisible();
    await builder.getByLabel('Campaign name', { exact: true }).fill('Creative batch recovery');
    // Changing the campaign name can autosave while a creative is still
    // uploading. The save can finish before Playwright observes the transient
    // "Unsaved changes" state, so verify the Livewire value and its saved state
    // instead of requiring that intermediate status to render.
    await expect.poll(() => builder.getByLabel('Campaign name', { exact: true })
        .evaluate(input => window.Alpine.$data(input).$wire.campaignName)).toBe('Creative batch recovery');
    await expect(builder.getByRole('status').filter({ hasText: 'Saved ·' })).toBeVisible({ timeout: 30_000 });
    const editUrl = page.url();
    await page.reload({ waitUntil: 'domcontentloaded' });
    releaseTransfer();
    await expect(page).toHaveURL(editUrl);
    await expect(list.locator('li')).toHaveCount(3);
    await expect.poll(() => list.locator('li [role="status"]').allTextContents(), { timeout: 30_000 })
        .toEqual(['Ready', 'Ready', 'Ready']);
    await builder.getByRole('navigation', { name: 'Campaign sections' }).getByRole('button', { name: 'Creative', exact: true }).click();
    await list.locator('li').last().getByRole('button', { name: 'Move up' }).click();
    await expect(list.locator('li').nth(1)).toContainText('vertical.png');
    await list.locator('li').nth(1).getByLabel('Replace', { exact: true })
        .setInputFiles(path.join(scratch, 'public', 'square.png'));
    await expect(list.locator('li').nth(1)).toContainText('square.png');
    await expect(list.locator('li').nth(1).getByText('Ready', { exact: true })).toBeVisible({ timeout: 25_000 });
    await list.locator('li').last().getByRole('button', { name: 'Remove', exact: true }).click();
    await expect(list.locator('li')).toHaveCount(2);
    const photo = await readFile(path.join(scratch, 'public', 'square.png'));
    let failOne = true;
    const failUpload = route => {
        if (failOne && route.request().postDataJSON()?.name === 'batch-2.png') {
            failOne = false;
            return route.fulfill({ status: 422, json: { message: 'This fixture upload failed.' } });
        }
        return route.continue();
    };
    const startUpload = /\/business\/ads\/creative-staging\/[^/]+\/start/;
    await page.route(startUpload, failUpload);
    await photos.setInputFiles(Array.from({ length: 10 }, (_, index) => ({
        name: `batch-${index + 1}.png`, mimeType: 'image/png', buffer: photo,
    })));
    await expect(list.locator('li')).toHaveCount(12);
    const failed = list.locator('li').filter({ hasText: 'This fixture upload failed.' });
    await expect(failed).toBeVisible();
    await failed.getByRole('button', { name: 'Retry', exact: true }).click();
    await expect(list.getByText('Ready', { exact: true })).toHaveCount(12, { timeout: 45_000 });
    await page.unroute(startUpload, failUpload);
    await builder.getByRole('button', { name: 'Review & preview', exact: true }).click();
    await openPlacementPreview(builder);
    await expect(builder.locator('.ad-preview-post-images img:not([aria-hidden="true"])')).toHaveCount(12);
    await expect(builder.locator('.ad-preview-post-images img:not([aria-hidden="true"])').first()).toHaveCSS('object-fit', 'contain');
    const imageGridBounds = await builder.locator('zulors-ad-preview .ad-preview-post-images').evaluate(element => ({
        width: element.getBoundingClientRect().width,
        cardWidth: element.closest('.ad-preview-card').getBoundingClientRect().width,
    }));
    assert.ok(imageGridBounds.width >= imageGridBounds.cardWidth - 3,
        `Post image grid fills its Feed card: ${JSON.stringify(imageGridBounds)}`);
    await expect(builder.locator('zulors-ad-preview .ad-options button')).toHaveCount(0);
    await builder.getByRole('button', { name: 'Enlarge image', exact: true }).first().click();
    const gallery = builder.getByRole('dialog', { name: 'Image preview' });
    await expect(gallery).toBeVisible();
    await gallery.getByRole('button', { name: 'Next image' }).click();
    await expect(gallery.getByText('2 / 12')).toBeVisible();
    await gallery.getByRole('button', { name: 'Close preview' }).click();
    await closePlacementPreview(builder);

    const placements = builder.locator('[data-ad-step="1"]')
        .getByRole('group', { name: 'Placements *', exact: true });
    const reelsPlacement = placements.getByRole('checkbox', { name: 'Reels', exact: true });
    await builder.getByRole('navigation', { name: 'Campaign sections' })
        .getByRole('button', { name: 'Campaign information', exact: true }).click();
    await expect(reelsPlacement).toBeEnabled();
    await reelsPlacement.check();
    await openPlacementPreview(builder);
    const preview = builder.locator('zulors-ad-preview');
    const reelTab = preview.getByRole('tab', { name: 'Reels', exact: true });
    await reelTab.click();
    const reelSequence = preview.locator('.is-reels [data-ad-media-sequence]');
    const reelImage = reelSequence.locator('img');
    await expect.poll(() => reelImage.evaluate(image => image.naturalWidth)).toBeGreaterThan(0);
    await expect(reelImage).toHaveCSS('object-fit', 'contain');
    await expect(reelSequence.getByText('2 / 12', { exact: true })).toBeVisible({ timeout: 8000 });
    await reelSequence.getByRole('button', { name: 'Previous media', exact: true }).click();
    await expect(reelSequence.getByText('1 / 12', { exact: true })).toBeVisible();
    const sidebarTab = preview.getByRole('tab', { name: /Sidebar|Mobile Explore Card/ });
    await sidebarTab.click();
    const sidebarSequence = preview.locator('.is-sidebar [data-ad-media-sequence]');
    await sidebarSequence.getByRole('button', { name: 'Next media', exact: true }).click();
    await expect(sidebarSequence.getByText('2 / 12', { exact: true })).toBeVisible();
    await closePlacementPreview(builder);
    await builder.getByRole('navigation', { name: 'Campaign sections' })
        .getByRole('button', { name: 'Creative', exact: true }).click();
    while (await list.locator('li').count()) {
        await list.locator('li').first().getByRole('button', { name: 'Remove', exact: true }).click();
    }
    const videos = builder.getByLabel('Add videos', { exact: true });
    await expect(videos).toBeEnabled();
    if (videoChecksAvailable) {
        let releaseVideo;
        const videoGate = new Promise(resolve => { releaseVideo = resolve; });
        const uploadRoute = 'https://r2-campaign-fixture.example.test/**';
        const holdVideo = async route => {
            if (route.request().method() === 'PUT') await videoGate;
            await route.fallback();
        };
        await page.route(uploadRoute, holdVideo);
        const feedVideo = builder.locator('zulors-ad-preview .ad-preview-card.is-feed .ad-preview-video');
        await videos.setInputFiles([videoFixture, portraitVideoFixture]);
        await expect(list.locator('li')).toHaveCount(2);
        try {
            await expect(list.getByText('Uploading', { exact: true }).first()).toBeVisible();
            await openPlacementPreview(builder);
            await preview.getByRole('tab', { name: 'Feed', exact: true }).click();
            await expect(feedVideo.getByRole('button', { name: 'Play video', exact: true })).toBeVisible();
            await expectFullWidthFeedMedia(feedVideo, 'video', 16 / 9);
        } finally {
            releaseVideo();
            await page.unroute(uploadRoute, holdVideo);
        }
        await expect(list.getByText('Ready', { exact: true })).toHaveCount(2, { timeout: 45_000 });
        await expect(builder.getByLabel('Add images', { exact: true })).toBeDisabled();
        await expect(feedVideo).toHaveCount(1);
        await expect(feedVideo.getByRole('button', { name: 'Play video', exact: true })).toBeVisible();
        await expectFullWidthFeedMedia(feedVideo, 'video', 16 / 9);
        await closePlacementPreview(builder);
        await builder.getByRole('navigation', { name: 'Campaign sections' })
            .getByRole('button', { name: 'Campaign information', exact: true }).click();
        await expect(reelsPlacement).toBeEnabled();
        await reelsPlacement.check();
        await openPlacementPreview(builder);
        await expect(reelTab).toBeVisible();
        await reelTab.click();
        await expect(reelTab).toHaveAttribute('aria-selected', 'true');
        const reelVideo = reelSequence.locator('video');
        await expect(reelVideo).toHaveCount(1);
        await expect.poll(() => reelVideo.evaluate(video => video.videoHeight), { timeout: 12000 }).toBe(320);
        await closePlacementPreview(builder);

        await builder.getByRole('navigation', { name: 'Campaign sections' })
            .getByRole('button', { name: 'Creative', exact: true }).click();
        await expect(videos).toBeEnabled();
        await list.locator('li').last().getByRole('button', { name: 'Remove', exact: true }).click();
        await expect(list.locator('li')).toHaveCount(1);
        await list.locator('li').first().getByLabel('Replace', { exact: true }).setInputFiles(portraitVideoFixture);
        await expect(list.locator('li')).toContainText('vertical.mp4');
        await expect(list.getByText('Ready', { exact: true })).toBeVisible({ timeout: 30_000 });
        await openPlacementPreview(builder);
        await preview.getByRole('tab', { name: 'Feed', exact: true }).click();
        await expectFullWidthFeedMedia(feedVideo, 'video', 180 / 320);
        await feedVideo.getByRole('button', { name: 'Play video', exact: true }).click();
        await expect.poll(() => feedVideo.locator('video').evaluate(video => video.videoHeight)).toBeGreaterThan(0);
        await expectFullWidthFeedMedia(feedVideo, 'video', 180 / 320);
        await expect(feedVideo.getByRole('slider', { name: 'Video position' })).toBeEnabled();
        await feedVideo.getByRole('button', { name: 'Unmute video' }).click();
        await expect(feedVideo.getByRole('button', { name: 'Mute video', exact: true })).toBeVisible();
    } else {
        console.log('Campaign video/Reels browser check skipped: ffmpeg and ffprobe are unavailable.');
    }
    assert.deepEqual(adEvents, []);
    assert.deepEqual(errors, []);
    await context.close();
    console.log('Creative batch: append, upload, draft during transfer, reload, reorder, replace and remove passed');
    }
} catch (error) {
    console.error(serverOutput.slice(-4000));
    const serverStatus = server.signalCode ?? server.exitCode;
    if (serverStatus !== null) console.error('PHP fixture server exited: ' + serverStatus);
    throw error;
} finally {
    await browser?.close();
    server.kill();
    await rm(scratch, { recursive: true, force: true });
}
