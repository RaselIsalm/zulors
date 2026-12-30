import {createHmac} from 'node:crypto';
import {readFile} from 'node:fs/promises';
import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import { mkdir, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { chromium, devices, expect } from '@playwright/test';

await mkdir('.local', { recursive: true });
const socket = createServer();
await new Promise(resolve => socket.listen(0, '127.0.0.1', resolve));
const port = socket.address().port;
await new Promise(resolve => socket.close(resolve));
const origin = `http://127.0.0.1:${port}`;
const scratch = await mkdtemp(path.join(tmpdir(), 'zulors-nowpayments-e2e-'));
const database = path.join(scratch, 'testing.sqlite');
await writeFile(database, '');
const env = { ...process.env, APP_ENV: 'testing', APP_URL: origin, APP_KEY: 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
    DB_URL: '', DB_CONNECTION: 'sqlite', DB_DATABASE: database, AD_BUILDER_TEST_DIR: scratch, BROADCAST_CONNECTION: 'null',
    CACHE_STORE: 'array', SESSION_DRIVER: 'file', QUEUE_CONNECTION: 'sync', MAIL_MAILER: 'array',
    BACKUP_EMAIL: 'tests@example.test', MAIL_FROM_ADDRESS: 'tests@example.test' };
const hook=execFileSync('php',['tests/browser/nowpayments-setup.php'],{env, encoding:'utf8'}).trim();
const server = spawn('php', ['-d', 'memory_limit=512M', '-S', '127.0.0.1:' + port, '-t', 'public', 'tests/browser/nowpayments-router.php'],
    { env, stdio: ['ignore', 'ignore', 'pipe'] });
let output = '';
server.stderr.on('data', chunk => { output += chunk; });
let browser;
try {
    await expect.poll(async () => { try { return (await fetch(origin + '/up')).status; } catch { return 0; } }).toBe(200);
    browser = await chromium.launch({ executablePath: process.env.AD_TEST_CHROMIUM || undefined });

    const address = '0x' + 'Ab12'.repeat(10);
    const permissions = ['clipboard-read', 'clipboard-write'];
    async function chooseCoin(page, code) {
        const dialog = page.getByRole('dialog');
        await expect(dialog.locator('input[value="usdtbsc"],input[value="bnbbsc"]')).toHaveCount(2);
        await expect(dialog.getByRole('group', { name: 'Coin and network' }).getByRole('radio')).toHaveCount(2);
        await expect(dialog.locator('select')).toHaveCount(0);
        await dialog.locator('label').filter({ has: page.locator('input[value="' + code + '"]') }).click();
        await expect(dialog.locator('input[value="' + code + '"]')).toBeChecked();
    }
    async function checkQuote(page, amount, ticker) {
        const dialog = page.getByRole('dialog');
        const canvas = dialog.locator('canvas');
        await expect(canvas).toBeVisible();
        await expect(canvas).toHaveAttribute('width', '416');
        const summary = dialog.locator('dl').first();
        await expect(summary.locator('dd')).toHaveText(ticker === 'BNB'
            ? ['USD 5.00', 'USD 0.20', 'USD 5.20']
            : ['USD 20.00', 'USD 0.00', 'USD 20.00']);
        const box = await summary.boundingBox();
        expect(box.y + box.height).toBeLessThanOrEqual((await dialog.getByRole('timer').boundingBox()).y);
        await expect(dialog).not.toContainText(/NOWPayments|Open full page|Close/);
        await expect(dialog.getByText(amount+' '+ticker, { exact: true })).toBeVisible();
        await expect(dialog.getByText(address)).toBeVisible();
        await expect(dialog.getByRole('button', {name: 'Close', exact: true})).toBeInViewport();
        assert.ok(await dialog.evaluate(el => el.scrollWidth <= el.clientWidth));
        const size = await canvas.boundingBox();
        assert.ok(size.width >= 180 && size.width === size.height);
        if (process.env.QR_TEST_OUTPUT) await page.screenshot({ path: process.env.QR_TEST_OUTPUT + '/' + ticker + page.viewportSize().width + '.png' });
        if (process.env.QR_TEST_OUTPUT) await canvas.screenshot({ path: process.env.QR_TEST_OUTPUT + '/' + ticker + '.png' });
        for (const [name, value] of [['Copy exact amount', amount], ['Copy wallet address', address]]) {
            await dialog.getByRole('button', {name, exact:true}).click();
            await expect.poll(() => page.evaluate(() => navigator.clipboard.readText())).toBe(value);
        }
    }

    const mobile = await browser.newContext({ ...devices['iPhone 14 Pro Max'], permissions });
    const phone = await mobile.newPage();
    await phone.route('https://sandbox.nowpayments.io/**', route => route.fulfill({body: 'Simulated invoice'}));
    await phone.route('**/api/wallet/deposit', route => {
        assert.equal(route.request().postDataJSON().pay_currency, 'bnbbsc');
        return route.fulfill({ json: { status: 'success', data: {
            is_hosted_checkout: true, order_id: 'mock-order', checkout_url: 'https://sandbox.nowpayments.io/payment?iid=1234',
            server_time: 1000, quote: { deposit_usd: '5.00', charge_usd: '0.20', total_usd: '5.20',
                code: 'bnbbsc', ticker: 'BNB', network: 'BSC / BEP20', amount: '0.01127339',
                address, expires_at: 2200, payment_id: '1234' },
        } } });
    });
    await phone.goto(origin+'/__nowpayments-test/login?theme=dark');
    await phone.goto(origin+'/wallet?action=deposit');
    await phone.locator('label').filter({has:phone.locator('input[value="nowpayments"]')}).click({timeout:15000});
    await phone.locator('input[inputmode="decimal"]').first().fill('5');
    await chooseCoin(phone, 'bnbbsc');
    await expect(phone.locator('html')).toHaveAttribute('data-theme', 'dark');
    await expect(phone.getByRole('dialog').getByRole('button', {name:'Close', exact:true}).locator('svg path')).toHaveCount(1);
    if (process.env.QR_TEST_OUTPUT) await phone.screenshot({path:process.env.QR_TEST_OUTPUT + '/picker.png'});
    await phone.getByRole('button',{name:'Continue', exact:true}).click();
    await checkQuote(phone, '0.01127339', 'BNB');
    await phone.setViewportSize({width:320, height:568});
    await checkQuote(phone, '0.01127339', 'BNB');
    await phone.getByRole('button', { name: 'Close', exact: true }).click();
    await expect(phone.getByRole('dialog')).toHaveCount(0);
    await phone.route('**/api/wallet/deposit', route => route.fulfill({json: {status: 'success', data: {
        is_hosted_checkout: true, order_id: 'mock-expired', checkout_url: 'https://sandbox.nowpayments.io/payment?iid=42',
        server_time: 2000, quote: {address, expires_at: 1999},
    }}}));
    await phone.goto(origin+'/wallet?action=deposit');
    await phone.locator('label').filter({has:phone.locator('input[value="nowpayments"]')}).click({timeout:15000});
    await phone.locator('input[inputmode="decimal"]').first().fill('5');
    await chooseCoin(phone, 'usdtbsc');
    await phone.getByRole('button', {name:'Continue', exact:true}).click();
    const fallback = phone.getByRole('dialog');
    await expect(fallback.locator('iframe').contentFrame().locator('body')).toContainText('Simulated invoice');
    await expect(fallback.locator('canvas')).toHaveCount(0);
    await expect(fallback).not.toContainText(/NOWPayments|Open full page|Close/);
    await fallback.getByRole('button', {name:'Close', exact:true}).click();
    await expect(fallback).toHaveCount(0);
    await mobile.close();
    console.log('Mobile BNB selection, QR, clipboard, narrow viewport and manual dismissal passed.');

    const context = await browser.newContext({permissions});
    const page = await context.newPage();
    page.on('pageerror',e=>console.log(e.message.slice(0,120)));
    await page.goto(origin+'/__nowpayments-test/login');
    await page.goto(origin+'/wallet?action=deposit');
    await page.locator('label').filter({has:page.locator('input[value="nowpayments"]')}).click({timeout:15000});
    await page.locator('input[inputmode="decimal"]').first().fill('20');
    await expect(page.locator('dl[aria-live="polite"] dd')).toHaveText(['USD 20.00','USD 0.00','USD 20.00']);
    console.log('USD preview passed');
    await chooseCoin(page, 'usdtbsc');
    const deposit=page.waitForResponse(r=>new URL(r.url()).pathname==='/api/wallet/deposit');
    await page.getByRole('dialog').getByRole('button',{name:'Continue',exact:true}).click();
    assert.equal((await deposit).ok(),true);
    const invoice=JSON.parse(await readFile(scratch+'/issued.json','utf8'));
    assert.equal(invoice.price_amount,20);
    assert.equal(new URL(invoice.success_url).origin,origin);
    await checkQuote(page, '19.97837595', 'USDT');
    await expect(page.locator('iframe[title="Crypto deposit"]')).toHaveCount(0);
    await expect(page).toHaveURL(url => url.pathname === '/wallet');
    const dialog = page.getByRole('dialog');
    // Simulate a second tab returning from full-page checkout before verification.
    const returned = await page.context().newPage();
    await returned.goto(invoice.success_url, { waitUntil: 'domcontentloaded' });
    const receipt = returned.getByRole('dialog');
    await expect(receipt.getByText(/Waiting for payment verification/)).toBeVisible({ timeout: 15000 });
    async function notify(status, paid) {
        const body = JSON.stringify({
            actually_paid: paid, invoice_id: 1234, order_id: invoice.order_id, pay_amount: '19.97837595',
            pay_currency: 'usdtbsc', payment_id: 789, payment_status: status, price_amount: 20, price_currency: 'usd',
        });
        const signature = createHmac('sha512', 'local-test').update(body).digest('hex');
        const response = await fetch(origin + hook, {
            method: 'POST', headers: { 'content-type': 'application/json', 'x-nowpayments-sig': signature }, body,
        });
        assert.equal(response.status, 204);
    }

    await notify('confirmed', '19.97837594');
    await expect(receipt.getByText(/0\.00000001 usdtbsc/i)).toBeVisible({ timeout: 18000 });
    await expect(dialog.getByText(/Payment detected/)).toBeVisible({timeout:18000});
    await expect(dialog.locator('canvas')).toHaveCount(0);
    await notify('finished', '19.97837595');
    await notify('finished', '19.97837595');
    await expect(dialog).toHaveCount(0, { timeout: 18000 });
    await expect(receipt).toHaveCount(0, { timeout: 18000 });
    await expect(returned).toHaveURL(url => !url.searchParams.has('np_order'));
    await returned.close();
    await page.locator('#transactions').getByText('Crypto deposit', {exact:false}).first().click({timeout:10000});
    await expect(dialog.getByText(/19\.97837595 usdtbsc/i)).toHaveCount(2, { timeout: 18000 });
    await expect(dialog.getByText('Completed', { exact: true })).toBeVisible();
    await dialog.getByRole('button', { name: 'Close', exact: true }).first().click();
    await page.goto(invoice.success_url, { waitUntil: 'domcontentloaded' });
    await expect(page).toHaveURL(url => url.pathname === '/wallet' && !url.searchParams.has('np_order'));
    await expect(dialog).toHaveCount(0);
    const ledger = await page.evaluate(async () => Object.values((await (await fetch('/api/wallet/transactions')).json()).data).flat());
    assert.equal(ledger.length, 1);
    assert.equal(ledger[0].status.key, 'completed');
    assert.equal(Number(ledger[0].amount.raw), 20);
    console.log('Native checkout and pending receipt auto-close, precise shortfall, duplicate signed events and one USD 20 ledger row passed.');
} catch (error) {
    console.error(output.slice(-350));
    throw error;
} finally {
    await browser?.close();
    server.kill();
    await rm(scratch, { recursive: true, force: true });
}
