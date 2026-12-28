import { expect, test } from '@playwright/test';

test.beforeEach(async ({ page }) => {
	await page.goto('/tests/browser/story-gesture-fixture.html');
	await expect(page.locator('#state')).toBeVisible();
});

test('left and right taps navigate frames while the reply control is excluded', async ({ page }) => {
	await page.mouse.click(40, 300);
	await expect(page.locator('#state')).toContainText('frame=0');
	await page.mouse.click(1000, 300);
	await expect(page.locator('#state')).toContainText('frame=1');
	await page.locator('.reply').click();
	await expect(page.locator('#state')).toContainText('group=1;frame=1');
});

test('long press pauses and resumes without changing the story', async ({ page }) => {
	await page.mouse.move(200, 300);
	await page.mouse.down();
	await page.waitForTimeout(300);
	await expect(page.locator('#state')).toContainText('paused=true');
	await page.mouse.up();
	await expect(page.locator('#state')).toContainText('paused=false');
	await expect(page.locator('#state')).toContainText('group=1;frame=1');
});

test('horizontal swipes change creator groups and start at the first frame', async ({ page }) => {
	await page.mouse.move(320, 300);
	await page.mouse.down();
	await page.mouse.move(230, 300, { steps: 5 });
	await page.mouse.up();
	await expect(page.locator('#state')).toContainText('group=2;frame=0');
	await page.mouse.move(230, 300);
	await page.mouse.down();
	await page.mouse.move(320, 300, { steps: 5 });
	await page.mouse.up();
	await expect(page.locator('#state')).toContainText('group=1;frame=0');
});

test('creator boundaries do not wrap and tap navigation crosses frame boundaries correctly', async ({ page }) => {
	await page.mouse.click(40, 300);
	await page.mouse.click(40, 300);
	await expect(page.locator('#state')).toContainText('group=0;frame=2');
	await page.mouse.click(40, 300);
	await page.mouse.click(40, 300);
	await expect(page.locator('#state')).toContainText('group=0;frame=0');
	await page.mouse.click(40, 300);
	await expect(page.locator('#state')).toContainText('group=0;frame=0');
	await page.mouse.move(220, 300);
	await page.mouse.down();
	await page.mouse.move(310, 300, { steps: 5 });
	await page.mouse.up();
	await expect(page.locator('#state')).toContainText('group=0;frame=0');
	await page.mouse.click(1000, 300);
	await page.mouse.click(1000, 300);
	await page.mouse.click(1000, 300);
	await expect(page.locator('#state')).toContainText('group=1;frame=0');

	for (let index = 0; index < 5; index += 1) await page.mouse.click(1000, 300);
	await expect(page.locator('#state')).toContainText('group=2;frame=2');
	await page.mouse.click(1000, 300);
	await expect(page.locator('#state')).toContainText('dismissed=true');
});

test('a partial downward drag snaps back and a full drag dismisses', async ({ page }) => {
	await page.mouse.move(200, 240);
	await page.mouse.down();
	await page.mouse.move(205, 330, { steps: 4 });
	await page.waitForTimeout(180);
	await page.mouse.up();
	await page.waitForTimeout(230);
	await expect(page.locator('#state')).toContainText('dismissed=false');
	await expect(page.locator('main')).not.toHaveAttribute('style', /translate3d/);

	await page.mouse.move(200, 240);
	await page.mouse.down();
	await page.mouse.move(205, 430, { steps: 4 });
	await page.mouse.up();
	await expect(page.locator('#state')).toContainText('dismissed=true', { timeout: 1000 });
});

test('emulated mobile touch can dismiss without changing the document URL', async ({ browser }) => {
	const context = await browser.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });
	const page = await context.newPage();
	await page.goto('/tests/browser/story-gesture-fixture.html');
	await expect(page.locator('#state')).toBeVisible();
	const client = await context.newCDPSession(page);
	await client.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x: 180, y: 300, id: 1 }] });
	await client.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: 185, y: 475, id: 1 }] });
	await client.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
	await expect(page.locator('#state')).toContainText('dismissed=true', { timeout: 1000 });
	await expect(page).toHaveURL(/story-gesture-fixture\.html$/);
	await context.close();
});
