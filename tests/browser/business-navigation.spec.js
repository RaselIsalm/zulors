import { expect, test } from '@playwright/test';

const base = process.env.CAMPAIGN_E2E_BASE_URL;
const login = process.env.CAMPAIGN_E2E_USER;
const password = process.env.CAMPAIGN_E2E_PASSWORD;
const configured = Boolean(base && login && password
	&& ['localhost', '127.0.0.1', '[::1]'].includes(new URL(base).hostname));

async function signIn(page) {
	await page.goto(new URL('/auth/login', base).href);
	await page.locator('input[name="authCreds.login"]').fill(login);
	await page.locator('form button[type="submit"]').click();
	await page.locator('input[name="authCreds.password"]').fill(password);
	await page.locator('form button[type="submit"]').click();
	await expect(page).not.toHaveURL(/\/auth\/login/);
}

async function clickBusinessSection(page, viewportWidth, tab) {
	if(viewportWidth > 1000) {
		await page.locator(`aside a[data-business-tab="${tab}"]`).click();
		return;
	}

	if(['campaign', 'settings', 'help'].includes(tab)) {
		await page.locator('.business-mobile-bottomnav label[for="business-more-toggle"]').click();
		await page.locator(`.business-mobile-more-list a[data-business-tab="${tab}"]`).click();
		return;
	}

	await page.locator(`.business-mobile-bottomnav a[data-business-tab="${tab}"]`).click();
}

async function performWithNavigationDecision(page, action, decision) {
	let dialogType = null;
	page.once('dialog', dialog => {
		dialogType = dialog.type();
		void dialog[decision]();
	});

	await action();
	expect(dialogType).toBe('confirm');
}

test.describe('Business navigation', () => {
	test.skip(!configured, 'Configure a local testing instance and a synthetic business account.');

	for(const viewport of [{ width: 1440, height: 900 }, { width: 390, height: 844 }]) {
		test(`dirty campaign saves and opens another business page without a browser dialog at ${viewport.width}px`, async ({ page }) => {
			await page.setViewportSize(viewport);
			await signIn(page);
			await page.goto(new URL('/business/ads/create', base).href);

			const campaignName = `Navigation draft ${Date.now()}`;
			await page.getByLabel('Campaign name').fill(campaignName);
			let dialogCount = 0;
			page.on('dialog', dialog => {
				dialogCount++;
				void dialog.dismiss();
			});

			await clickBusinessSection(page, viewport.width, 'settings');
			await expect(page).toHaveURL(/\/business\/settings\/?$/);
			expect(dialogCount).toBe(0);

			await page.goto(new URL('/business/ads?type=draft', base).href);
			await expect(page.getByRole('link', { name: campaignName, exact: true })).toBeVisible();
		});

		test(`business section links navigate and mark the active section at ${viewport.width}px`, async ({ page }) => {
			await page.setViewportSize(viewport);
			await signIn(page);
			await page.goto(new URL('/business', base).href);

			const sections = [
				{ tab: 'overview', path: '/business' },
				{ tab: 'campaign', path: '/business/ads' },
				{ tab: 'marketplace', path: '/business/market' },
				{ tab: 'jobs', path: '/business/jobs' },
				{ tab: 'wallet', path: '/business/wallet' },
				{ tab: 'settings', path: '/business/settings' },
				{ tab: 'help', path: '/document/help-center' },
			];

			for(const section of sections) {
				const sectionLink = viewport.width > 1000
					? page.locator(`aside a[data-business-tab="${section.tab}"]`)
					: (['campaign', 'settings', 'help'].includes(section.tab)
						? page.locator(`.business-mobile-more-list a[data-business-tab="${section.tab}"]`)
						: page.locator(`.business-mobile-bottomnav a[data-business-tab="${section.tab}"]`));

				if(section.tab === 'wallet' && await sectionLink.count() === 0) continue;

				await clickBusinessSection(page, viewport.width, section.tab);
				await expect(page).toHaveURL(new RegExp(`${section.path.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}/?$`));

				const activeItem = viewport.width > 1000
					? page.locator(`aside a[data-business-tab="${section.tab}"].sidenav-active`)
					: (['campaign', 'settings', 'help'].includes(section.tab)
						? page.locator('.business-mobile-bottomnav [data-business-tab="more"].business-mobile-nav-item-active')
						: page.locator(`.business-mobile-bottomnav a[data-business-tab="${section.tab}"].business-mobile-nav-item-active`));
				await expect(activeItem).toBeVisible();
			}
		});

		test(`unsaved business settings stay protected on navigation at ${viewport.width}px`, async ({ page }) => {
			await page.setViewportSize(viewport);
			await signIn(page);
			await page.goto(new URL('/business/settings', base).href);
			await page.locator('a[href*="/business/settings/edit"]').click();
			await expect(page).toHaveURL(/\/business\/settings\/edit\/?$/);

			const businessName = page.locator('input[name="formData.name"]');
			await expect(businessName).toBeVisible();
			await businessName.fill(`Unsaved navigation check ${Date.now()}`);
			const editUrl = page.url();

			await performWithNavigationDecision(page, () => page.goBack(), 'dismiss');
			await expect(page).toHaveURL(editUrl);
			await expect(businessName).toHaveValue(/Unsaved navigation check/);

			await performWithNavigationDecision(page, () => clickBusinessSection(page, viewport.width, 'jobs'), 'dismiss');
			await expect(page).toHaveURL(editUrl);
			await expect(businessName).toHaveValue(/Unsaved navigation check/);

			await performWithNavigationDecision(page, () => clickBusinessSection(page, viewport.width, 'jobs'), 'accept');
			await expect(page).toHaveURL(/\/business\/jobs\/?$/);

			await page.goBack();
			await expect(page).toHaveURL(editUrl);
			await businessName.fill(`Forward navigation check ${Date.now()}`);
			await performWithNavigationDecision(page, () => page.goForward(), 'dismiss');
			await expect(page).toHaveURL(editUrl);
			await expect(businessName).toHaveValue(/Forward navigation check/);

			await performWithNavigationDecision(page, () => page.goForward(), 'accept');
			await expect(page).toHaveURL(/\/business\/jobs\/?$/);
		});
	}
});
