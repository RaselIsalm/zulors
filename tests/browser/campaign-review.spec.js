import { expect, test } from '@playwright/test';

const base = process.env.CAMPAIGN_E2E_BASE_URL;
const login = process.env.CAMPAIGN_E2E_USER;
const password = process.env.CAMPAIGN_E2E_PASSWORD;
const draft = process.env.CAMPAIGN_E2E_REVIEW_PATH;
const galleryDraft = process.env.CAMPAIGN_E2E_GALLERY_PATH;
const portraitVideo = process.env.CAMPAIGN_E2E_VIDEO;
const landscapeVideo = process.env.CAMPAIGN_E2E_LANDSCAPE_VIDEO;
const local = Boolean(base && ['localhost', '127.0.0.1', '[::1]'].includes(new URL(base).hostname));

async function signIn(page) {
    await page.goto(new URL('/auth/login', base).href);
    await page.locator('input[name="authCreds.login"]').fill(login);
    await page.locator('form button[type="submit"]').click();
    await page.locator('input[name="authCreds.password"]').fill(password);
    await page.locator('form button[type="submit"]').click();
    await expect(page).not.toHaveURL(/\/auth\/login/);
}

for (const width of [320, 390, 430, 1440]) {
    test(`review at ${width}px keeps placement, opens local chat, and fits the viewport`, async ({ page }) => {
        test.skip(!local || !login || !password || !draft || !portraitVideo || !landscapeVideo,
            'Configure a local review draft with two videos and a synthetic advertiser.');
        await page.setViewportSize({ width, height: 900 });
        const liveRequests = [];
        page.on('request', request => {
            const path = new URL(request.url()).pathname;
            if (/\/api\/ads\/|\/ads\/\d+\/message/.test(path)
                || (request.method() !== 'GET' && /\/api\/.*(?:messenger|wallet)\//.test(path))) {
                liveRequests.push(request.url());
            }
        });
        await signIn(page);
        liveRequests.length = 0;
        let portraitRequests = 0;
        let landscapeRequests = 0;
        await page.route('**/ad-review-e2e/landscape.mp4', async route => {
            landscapeRequests++;
            await route.fulfill({ path: landscapeVideo, contentType: 'video/mp4' });
        });
        await page.route('**/ad-review-e2e/portrait.mp4', async route => {
            portraitRequests++;
            if (portraitRequests === 1 && width === 390) {
                await route.fulfill({ status: 503 });
                return;
            }
            if (width === 390) await new Promise(resolve => setTimeout(resolve, 500));
            await route.fulfill({ path: portraitVideo, contentType: 'video/mp4' });
        });

        await page.goto(new URL(draft, base).href);
        if (width === 430) {
            await page.evaluate(() => {
                document.documentElement.dataset.theme = 'dark';
                document.body.dataset.theme = 'dark';
            });
            await page.addStyleTag({ url: new URL('/build/assets/business-main-dark.css', base).href });
        }
        const review = page.locator('.ad-review-grid');
        const feed = review.getByRole('tab', { name: 'Feed', exact: true });
        const reels = review.getByRole('tab', { name: 'Reels', exact: true });
        const sidebar = review.getByRole('tab', { name: width < 1024 ? 'Mobile Explore Card' : 'Sidebar', exact: true });
        await expect(feed).toHaveAttribute('aria-selected', 'true');
        await expect(sidebar).toBeVisible();
        await expect(review.locator('.ad-review-row')).toHaveCount(5);
        await expect(review).toContainText('Maximum campaign spend');
        await expect(review).toContainText('More funds needed');
        expect(landscapeRequests).toBe(0);
        if (width === 1440) {
            await review.getByRole('button', { name: 'Play video', exact: true }).click();
            await expect.poll(() => review.locator('video').evaluate(el => el.videoWidth / el.videoHeight)).toBeCloseTo(16 / 9);
            await expect.poll(() => review.locator('video').evaluate(el => el.paused)).toBe(false);
        }
        await review.getByRole('button', { name: 'Message', exact: true }).click();
        await expect(review.getByRole('dialog', { name: 'Messenger preview' })).toBeVisible();
        await page.keyboard.press('Escape');
        await review.getByText('Budget details', { exact: true }).click();
        await expect(review).toContainText('Budget-based maximum billable views');
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
        const previewBox = await review.locator('.ad-review-preview').boundingBox();
        const summaryBox = await review.locator('.ad-review-summary').boundingBox();
        if (width < 1024) expect(previewBox.y).toBeLessThan(summaryBox.y);
        else expect(previewBox.x).toBeGreaterThan(summaryBox.x);

        await feed.focus();
        await page.keyboard.press('ArrowRight');
        await expect(reels).toBeFocused();
        await expect(feed).toHaveAttribute('aria-selected', 'true');
        await page.keyboard.press('Enter');
        await expect(reels).toHaveAttribute('aria-selected', 'true');
        await review.getByRole('button', { name: 'Safe zone' }).click();
        await expect(review.locator('.has-safe-zone')).toBeVisible();
        await expect(review.locator('video')).toHaveCount(1);
        expect(portraitRequests).toBe(0);
        await review.getByRole('button', { name: 'Play video', exact: true }).click();
        if (width === 390) {
            await expect(review.getByRole('alert')).toContainText('Media could not load');
            await review.getByRole('button', { name: 'Retry', exact: true }).click();
            await expect(review.getByRole('status').filter({ hasText: 'Loading video' })).toBeVisible();
        }
        await expect.poll(() => review.locator('video').evaluate(el => el.paused)).toBe(false);
        await expect.poll(() => review.locator('video').evaluate(el => el.videoWidth / el.videoHeight)).toBeCloseTo(9 / 16);
        const seek = review.getByRole('slider', { name: 'Video position' });
        await expect(seek).toBeEnabled();
        await seek.focus();
        await seek.press('ArrowRight');
        await seek.press('ArrowRight');
        await expect.poll(() => review.locator('video').evaluate(el => el.currentTime)).toBeGreaterThan(0.1);
        await review.getByRole('button', { name: 'Unmute video' }).click();
        await expect(review.getByRole('button', { name: 'Mute video', exact: true })).toBeVisible();

        const message = review.getByRole('button', { name: 'Message', exact: true });
        await message.click();
        const messenger = review.getByRole('dialog', { name: 'Messenger preview' });
        await expect(messenger).toBeVisible();
        await expect(messenger).toContainText('Hello from the preview');
        await expect.poll(() => review.locator('video').evaluate(el => el.paused)).toBe(true);
        await page.keyboard.press('Escape');
        await expect(messenger).toBeHidden();
        await expect(message).toBeFocused();
        await review.getByRole('button', { name: 'Play video', exact: true }).click();
        await expect.poll(() => review.locator('video').evaluate(el => el.paused)).toBe(false);
        await review.getByRole('button', { name: 'Submit for review', exact: true }).evaluate(button => {
            button.scrollIntoView({ block: 'start', behavior: 'instant' });
        });
        await expect.poll(() => review.locator('video').evaluate(el => el.paused)).toBe(true);

        await sidebar.click();
        await expect(sidebar).toHaveAttribute('aria-selected', 'true');
        await expect(review.locator('video')).toHaveCount(1);
        expect(await review.locator('video').getAttribute('src')).toBeNull();
        await expect(review.getByRole('heading', { name: /দীর্ঘ বাংলা/ })).toBeVisible();
        await review.getByRole('button', { name: 'Message', exact: true }).click();
        await expect(review.getByRole('dialog', { name: 'Messenger preview' })).toBeVisible();
        await page.keyboard.press('Escape');
        await review.getByRole('button', { name: 'Edit Schedule & duration' }).click();
        await page.locator('[data-ad-step="5"]').getByRole('button', { name: 'Review & Preview' }).click();
        await expect(sidebar).toHaveAttribute('aria-selected', 'true');
        await review.getByRole('button', { name: 'Submit for review', exact: true }).click();
        await expect(review.getByRole('button', { name: 'Confirm submission' })).toBeVisible();
        await review.getByRole('button', { name: 'Cancel', exact: true }).click();
        await expect(review.getByRole('button', { name: 'Submit for review', exact: true })).toBeFocused();
        expect(liveRequests).toEqual([]);
    });
}

test('boosted Feed gallery opens and moves between images with keyboard', async ({ page }) => {
    test.skip(!local || !login || !password || !galleryDraft, 'Configure a local boosted image gallery draft and synthetic advertiser.');
    await signIn(page);
    await page.route('**/ad-review-e2e/*.png', route => route.fulfill({
        body: Buffer.from('iVBORw0KGgoAAAANSUhEUgAAABgAAAAYCAIAAABvFaqvAAAAIklEQVR4nGNgGAWjYBSMglEwCkbBKBgFo2AUjIJRMApGAQAG2AABAbqyDAAAAABJRU5ErkJggg==', 'base64'),
        contentType: 'image/png',
    }));
    await page.goto(new URL(galleryDraft, base).href);
    const enlarge = page.getByRole('button', { name: 'Enlarge image' }).first();
    await enlarge.focus();
    await page.keyboard.press('Enter');
    const dialog = page.getByRole('dialog', { name: 'Image preview' });
    await expect(dialog.getByRole('img')).toHaveAttribute('src', /first\.png$/);
    await dialog.getByRole('button', { name: 'Next image' }).click();
    await expect(dialog.getByRole('img')).toHaveAttribute('src', /second\.png$/);
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await expect(enlarge).toBeFocused();
});
