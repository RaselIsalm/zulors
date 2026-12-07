import { expect, test } from '@playwright/test';

const base = process.env.CAMPAIGN_E2E_BASE_URL;
const login = process.env.CAMPAIGN_E2E_USER;
const password = process.env.CAMPAIGN_E2E_PASSWORD;
const configured = !!(base && login && password && ['localhost', '127.0.0.1', '[::1]'].includes(new URL(base).hostname));

for (const viewport of [{ width: 1440, height: 900 }, { width: 390, height: 844 }]) {
    test(`campaigns save manually and resume at ${viewport.width}px`, async ({ page }) => {
        test.skip(!configured, 'Configure a local testing instance and a synthetic advertiser.');

        await page.setViewportSize(viewport);
        await page.goto(new URL('/auth/login', base).href);
        await page.locator('input[name="authCreds.login"]').fill(login);
        await page.locator('form button[type="submit"]').click();
        await page.locator('input[name="authCreds.password"]').fill(password);
        await page.locator('form button[type="submit"]').click();
        await expect(page).not.toHaveURL(/\/auth\/login/);
        await page.goto(new URL('/business/ads/create', base).href);
        const name = `Manual draft ${Date.now()}`;
        const sections = page.getByRole('navigation', { name: 'Campaign sections' });
        const openStep = name => sections.getByRole('button', { name, exact: true }).click();

        await page.getByLabel('Campaign name').fill(name);
        await openStep('Content & CTA');
        await page.locator('input[name="formData.title"]').fill('Independent campaign');
        await page.getByRole('button', { name: 'Save Draft', exact: true }).click();
        await expect(page.locator('.campaign-save-bar [role="status"]')).toContainText('Saved ·');
        const firstUrl = page.url();
        await page.reload();
        await expect(page.getByLabel('Campaign name')).toHaveValue(name);

        await page.locator('[data-campaign-create]:visible').first().click();
        await expect(page).toHaveURL(/\/business\/ads\/create/);
        await expect(page).not.toHaveURL(firstUrl);
        await expect(page.getByLabel('Campaign name')).toHaveValue('');

        await page.getByRole('button', { name: 'Save & Exit' }).click();
        await expect(page).toHaveURL(/type=draft/);
        await page.getByRole('link', { name, exact: true }).click();
        await expect(page).toHaveURL(firstUrl);
        await expect(page.locator('input[name="formData.title"]')).toHaveValue('Independent campaign');
        await openStep('Creative');
        await expect(page.getByRole('heading', { name: 'Creative', exact: true })).toBeFocused();
        await page.reload();
        await expect(page.locator('input[name="formData.title"]')).toHaveValue('Independent campaign');

        if (viewport.width > 1000) {
            await openStep('Creative');
            const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAABgAAAAYCAIAAABvFaqvAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAFklEQVQ4jWNgGAWjYBSMglEwCoYPAAAG2AABAbqyDAAAAABJRU5ErkJggg==', 'base64');
            await page.locator('#ad-file-creative').setInputFiles({ name: 'creative.png', mimeType: 'image/png', buffer: png });
            await expect(page.getByText('creative.png', { exact: true }).or(page.getByText('Saved creative', { exact: true }))).toBeVisible();
            await openStep('Content & CTA');
            await page.locator('textarea[name="formData.content"]').fill('A test campaign caption.');
            await page.locator('#ad-picker-cta_type').click();
            await page.getByRole('button', { name: 'No button', exact: true }).click();
            await openStep('Audience & budget');
            await page.locator('input[name="formData.total_budget"]').fill('20');
            await openStep('Review & preview');
            await page.getByRole('button', { name: 'Submit for review', exact: true }).click();
            await page.getByRole('button', { name: 'Confirm submission' }).click();
            await expect(page).toHaveURL(/\/business\/ads$/);
            await expect(page.getByRole('row').filter({ hasText: name })).toContainText('In Review');
        }
    });
}
