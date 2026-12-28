import assert from 'node:assert/strict';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { mkdtemp, readFile, rm, mkdir } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { build, preview } from 'vite';
import vue from '@vitejs/plugin-vue';
import { chromium } from 'playwright';

const root = fileURLToPath(new URL('../../', import.meta.url));
const scratch = await mkdtemp(path.join(tmpdir(), 'zulors-mobile-actions-'));
const manifest = JSON.parse(await readFile(path.join(root, 'public/build/manifest.json'), 'utf8'));

await mkdir(scratch, { recursive: true });
await build({
	configFile: false,
	envFile: false,
	publicDir: false,
	root,
	plugins: [vue()],
	resolve: {
		dedupe: ['vue'],
		alias: {
			'@': path.join(root, 'resources/js/spa'),
			'@M': path.join(root, 'resources/js/spa/apps/mobile'),
		},
	},
	build: {
		outDir: scratch,
		rollupOptions: { input: path.join(root, 'tests/browser/mobile-commerce-actions.html') },
	},
	logLevel: 'error',
});

const server = await preview({
	configFile: false,
	envFile: false,
	root,
	build: { outDir: scratch },
	preview: { host: '127.0.0.1', port: 0 },
});

let browser;
try {
	browser = await chromium.launch({
		headless: true,
		...(process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH
			? { executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH }
			: {}),
	});

	for(const width of [320, 360, 390, 430]) {
		for(const kind of ['market', 'job']) {
			const page = await browser.newPage({ viewport: { width, height: 844 }, isMobile: true, hasTouch: true });
			const pageErrors = [];
			page.on('pageerror', (error) => pageErrors.push(error.message));
			page.setDefaultTimeout(10000);

			await page.goto(`http://127.0.0.1:${server.httpServer.address().port}/tests/browser/mobile-commerce-actions.html?kind=${kind}`);
			await page.addStyleTag({ path: path.join(root, 'public/build', manifest['resources/css/spa/apps/mobile/main.css'].file) });
			const button = page.locator('.mobile-safe-toolbar button[aria-haspopup="menu"]');
			await button.waitFor({ state: 'visible' });
			assert.equal(await button.getAttribute('aria-label'), 'More', `${kind} plus button accessible name at ${width}px`);
			assert.ok(await button.locator('svg').evaluate((svg) => svg.innerHTML.trim().length > 0), `${kind} plus SVG rendered at ${width}px`);

			const buttonBounds = await button.boundingBox();
			const buttonStyle = await button.evaluate((element) => ({ className: element.className, minWidth: getComputedStyle(element).minWidth, minHeight: getComputedStyle(element).minHeight, sheets: [...document.styleSheets].map((sheet) => sheet.href) }));
			assert.ok(buttonBounds && buttonBounds.width >= 44 && buttonBounds.height >= 44, `${kind} plus button touch target at ${width}px: ${JSON.stringify({ buttonBounds, buttonStyle })}`);
			assert.ok(buttonBounds.x >= 0 && buttonBounds.x + buttonBounds.width <= width, `${kind} plus button fits the viewport at ${width}px`);

			await button.tap();
			await page.getByRole('menu').waitFor({ state: 'visible' });
			assert.equal(await button.getAttribute('aria-expanded'), 'true');
			assert.equal(await page.getByRole('menuitem').count(), 2, `${kind} menu has create and bookmark actions at ${width}px`);

			const createLink = page.getByRole('menuitem').first();
			assert.match(await createLink.innerText(), kind === 'job' ? /Create job/ : /Create product/);
			assert.equal(await createLink.getAttribute('href'), kind === 'job' ? '/business/jobs/create' : '/business/market/create');
			assert.equal(await page.getByRole('menuitem').last().getAttribute('href'), kind === 'job' ? '/saved/jobs' : '/saved/products');

			const menuBounds = await page.getByRole('menu').boundingBox();
			assert.ok(menuBounds && menuBounds.x >= 0 && menuBounds.x + menuBounds.width <= width, `${kind} menu fits the viewport at ${width}px`);
			assert.deepEqual(pageErrors, [], `${kind} browser errors at ${width}px`);
			assert.deepEqual(await page.evaluate(() => window.mobileCommerceErrors), [], `${kind} Vue errors at ${width}px`);
			await page.close();
		}
	}

	console.log('Mobile commerce actions: 8 device/page combinations passed (320, 360, 390, 430px; Market and Jobs).');
} finally {
	await browser?.close();
	await new Promise((resolve) => server.httpServer.close(resolve));
	await rm(scratch, { recursive: true, force: true });
}
