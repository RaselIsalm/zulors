import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import { mkdir, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { chromium, expect } from '@playwright/test';

await mkdir('.local', { recursive: true });
const socket = createServer();
await new Promise(resolve => socket.listen(0, '127.0.0.1', resolve));
const port = socket.address().port;
await new Promise(resolve => socket.close(resolve));
const origin = `http://127.0.0.1:${port}`;
const scratch = await mkdtemp(path.join(tmpdir(), 'zulors-binance-e2e-'));
const database = path.join(scratch, 'testing.sqlite');
await writeFile(database, '');
const mailCheckout = process.env.BINANCE_MAIL_QA === '1';
const env = { ...process.env, APP_ENV: 'testing', APP_URL: origin, APP_KEY: 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
    BINANCE_MAIL_CHECKOUT: mailCheckout ? 'true' : 'false', DB_CONNECTION: 'sqlite', DB_DATABASE: database, AD_BUILDER_TEST_DIR: scratch, BROADCAST_CONNECTION: 'null',
    CACHE_STORE: 'array', SESSION_DRIVER: 'file', QUEUE_CONNECTION: 'sync', MAIL_MAILER: 'array',
    BACKUP_EMAIL: 'tests@example.test', MAIL_FROM_ADDRESS: 'tests@example.test' };
execFileSync('php', ['tests/browser/binance-setup.php'], { env, stdio: 'inherit' });
const server = spawn('php', ['-d', 'memory_limit=512M', '-S', '127.0.0.1:' + port, '-t', 'public', 'tests/browser/binance-router.php'],
    { env, stdio: ['ignore', 'ignore', 'pipe'] });
let output = '';
server.stderr.on('data', chunk => { output += chunk; });
let browser;
let activePage;
try {
    await expect.poll(async () => { try { return (await fetch(origin + '/up')).status; } catch { return 0; } }).toBe(200);
    browser = await chromium.launch({ executablePath: process.env.AD_TEST_CHROMIUM || undefined });
    for (const width of [320, 390, 1440]) {
        const context = await browser.newContext({ viewport: { width, height: 900 }, ...(width < 768 ? { isMobile: true, hasTouch: true, userAgent: 'Mozilla/5.0 (Linux; Android 14; Pixel 7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Mobile Safari/537.36' } : {}), permissions: ['clipboard-read', 'clipboard-write'], acceptDownloads: true });
        const page = await context.newPage();
        activePage = page;
        await page.addInitScript(theme => localStorage.setItem('theme', theme), width === 390 ? 'dark' : 'light');
        await page.goto(origin + '/__binance-test/login/owner');
        await page.getByRole('button', { name: /^Deposit money/ }).click();
        const dialog = page.getByRole('dialog');
        await dialog.getByRole('radio', { name: 'Binance', exact: true }).check();
        await dialog.getByRole('spinbutton').first().fill('4.99');
        await expect(dialog.getByRole('button', { name: 'Continue', exact: true })).toBeDisabled();
        await dialog.getByRole('spinbutton').first().fill('5');
        await expect(dialog.getByRole('button', { name: 'Continue', exact: true })).toBeEnabled();
        await dialog.getByRole('spinbutton').first().fill('10');
        await dialog.getByRole('button', { name: 'Continue', exact: true }).click();
        await expect(page).toHaveURL(/\/payment\/binance\/[\da-f-]+$/);
        const checkout = page.url();
        await expect(page.getByRole('heading', { name: 'Binance', exact: true })).toBeVisible();
        await expect(page.locator('.amount')).toBeVisible();
        await expect(page.locator('[data-save-qr]')).toBeVisible();
        assert.equal(await page.locator('.amount').evaluate(el => getComputedStyle(el).whiteSpace), 'nowrap');
        assert(await page.locator('.amount').evaluate(el => el.scrollHeight <= 45));
        const canvas = await page.locator('canvas').evaluate(el => ({ width: el.width, pixels: [...el.getContext('2d').getImageData(0, 0, el.width, el.height).data].some(value => value === 0) }));
        assert.equal(canvas.width, 280);
        assert(canvas.pixels);
        await page.locator('canvas').screenshot({ path: `.local/binance-qr-${width}.png` });
        await expect(page.locator('html')).toHaveAttribute('data-theme', width === 390 ? 'dark' : 'light');
        await page.getByRole('button', { name: 'Copy address', exact: true }).click();
        await expect(page.locator('[data-copy-feedback]')).toHaveText('Address copied');
        assert.equal(await page.evaluate(() => navigator.clipboard.readText()), '0x' + '1'.repeat(40));
        const download = page.waitForEvent('download');
        await page.getByRole('button', { name: 'Save QR', exact: true }).click();
        await (await download).saveAs(`.local/binance-saved-${width}.png`);
        assert.equal((await download).suggestedFilename(), 'binance-deposit-address.png');
        assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
        await page.screenshot({ path: `.local/binance-checkout-${width}.png`, fullPage: true });
        const adminTheme = width === 390 ? 'dark' : 'light';
        const admin = await browser.newPage({
            viewport: { width: 1440, height: 900 },
            colorScheme: adminTheme === 'dark' ? 'light' : 'dark',
        });
        await admin.goto(origin + '/__binance-test/login/reviewer');
        await admin.goto(origin + '/switch-theme/' + adminTheme);
        if (mailCheckout) {
            const order = checkout.split('/').at(-1);
            await expect(page.getByRole('button', { name: 'Paid', exact: true })).toHaveCount(0);
            await expect(page.locator('[data-time-left]')).toContainText(/QR expires in (10:00|9:[0-5][0-9])/);
            await expect(page.getByLabel('Transaction hash (TxID)')).toHaveCount(0);
            if (width === 320) {
                const statusUrl = await page.locator('[data-checkout-status]').getAttribute('data-url');
                await page.route(statusUrl, route => route.fulfill({
                    json: { state: 'quote_expired', time: Math.ceil(Date.now() / 1000) + 601 },
                }));
                await expect(page.locator('[data-payment-code]')).toBeHidden();
                await expect(page.getByText('This QR has expired.', { exact: false })).toBeVisible();
                await expect(page.locator('[data-deposit-support]')).toBeVisible();
                await page.unroute(statusUrl);
                await page.reload();
                await expect(page.locator('[data-payment-code]')).toBeVisible();
            }
            await admin.goto(origin + '/admin/payments?binance_order=' + order);
            await admin.locator('a[href*="/admin/payments/show/"]').first().click();
            await expect(admin.locator('html')).toHaveAttribute('data-theme', adminTheme);
            const heading = admin.getByRole('heading', { name: 'Binance receipt and ownership review' });
            const card = admin.locator('section').filter({ has: heading });
            const foreground = adminTheme === 'dark' ? 'rgb(255, 255, 255)' : 'rgb(16, 18, 20)';
            const surface = adminTheme === 'dark' ? 'rgb(17, 17, 17)' : 'rgb(255, 255, 255)';
            const inputSurface = adminTheme === 'dark' ? 'rgb(32, 35, 39)' : 'rgb(243, 244, 247)';
            const transferId = card.getByLabel('Binance off-chain transfer ID');
            const verifyButton = card.getByRole('button', { name: 'Verify Binance transfer' });
            await expect(heading).toHaveCSS('color', foreground);
            await expect(card).toHaveCSS('background-color', surface);
            await expect(card.locator('label').first()).toHaveCSS('color', foreground);
            await expect(transferId).toHaveCSS('color', foreground);
            await expect(transferId).toHaveCSS('background-color', inputSurface);
            await expect(verifyButton).toHaveCSS('color', foreground);
            await transferId.fill('Off-chain Transfer 4480591' + width);
            await admin.getByLabel('Received amount (USDT)').fill('10');
            await admin.getByLabel('Deposit time (UTC').fill(new Date().toISOString().slice(0, 19).replace('T', ' '));
            await admin.getByLabel('Verification evidence / decision reason', { exact: false }).first().fill('Synthetic QA only: recipient account and order owner independently verified.');
            await admin.getByRole('checkbox').first().check();
            await admin.getByRole('button', { name: 'Verify Binance transfer' }).click();
            await expect(page).toHaveURL(/\/wallet.*#transactions/);
            await expect(page.locator('#transactions').getByRole('button', { name: /Binance.*Processing/ })).toHaveCount(1);
            await expect.poll(() => {
                const status = execFileSync('php', ['-r', 'require "tests/browser/ad-builder-bootstrap.php"; $id = App\\Models\\Payment::where("payment_uuid", $argv[1])->value("id"); $order = App\\Models\\BinanceDeposit::where("payment_id", $id)->firstOrFail(); app(App\\Services\\Payment\\Binance\\BinanceDepositService::class)->finalizeInternal($order->id); echo $order->fresh()->state;', order], { env, encoding: 'utf8' });
                return status.trim();
            }, { timeout: 15000 }).toBe('credited');
            await expect(page.locator('#transactions').getByRole('button', { name: /Binance.*Processing/ })).toHaveCount(0);
            await expect(page.locator('#transactions').getByRole('button', { name: /Binance.*Completed/ })).toHaveCount([320, 390, 1440].indexOf(width) + 1);
        } else {
            await page.getByLabel('Transaction hash (TxID)', { exact: true }).fill('0x' + String(width).padStart(64, 'a'));
            await page.getByRole('button', { name: 'Paid', exact: true }).click();
            await expect(page).toHaveURL(/\/wallet.*#transactions/);
            await expect(page.locator('#transactions')).toContainText('Pending');
            await expect(page.locator('#transactions')).toContainText('Binance');
            await expect(page.locator('#transactions')).toContainText('$10');
            await admin.goto(origin + '/admin/acquiring/edit/binance');
            await expect(admin.getByRole('heading', { name: 'Binance deposits', exact: true })).toBeVisible();
            await expect(admin.getByText('Manual review is active.', { exact: false })).toBeVisible();
            await expect(admin.locator('[name="formData.usd_rate"], #binance-coin')).toHaveCount(0);
            await expect(admin.getByText('1 USDT = $1 wallet credit.', { exact: false })).toBeVisible();
            await admin.goto(origin + '/admin/payments');
            await admin.locator('a[href*="/admin/payments/show/"]').first().click();
            await expect(admin.getByRole('heading', { name: 'Binance receipt and ownership review' })).toBeVisible();
            await admin.locator('#review-note').fill('Synthetic QA only: receipt and owner checked in isolated test database.');
            await admin.getByRole('checkbox').last().check();
            await admin.getByRole('button', { name: 'Approve and credit wallet', exact: true }).click();
            await expect(admin.getByText('Deposit review saved.', { exact: true })).toBeVisible();
            await expect(page.locator('#transactions')).toContainText('Completed', { timeout: 30000 });
            await expect(page.locator('#transactions')).not.toContainText('Pending', { timeout: 35000 });
            await expect(page.locator('#transactions').getByRole('button', { name: /Binance.*Completed/ })).toHaveCount([320, 390, 1440].indexOf(width) + 1);
            await page.goto(checkout);
            await expect(page.locator('.status')).toHaveText('Credited');
        }
        await admin.close();
        await context.close();
        console.log(`${width}px: Binance ${mailCheckout ? 'receipt review' : 'legacy hash claim'}, QR/copy/save, wallet history and credit passed`);
    }
} catch (error) {
    console.error('Failed page: ' + activePage?.url());
    if (activePage && !activePage.isClosed()) { await activePage.screenshot({ path: '.local/binance-browser-failure.png', fullPage: true }); console.error((await activePage.locator('body').innerText()).slice(0, 800)); }
    console.error(output.slice(-2500));
    throw error;
} finally {
    await browser?.close();
    server.kill();
    await rm(scratch, { recursive: true, force: true });
}
