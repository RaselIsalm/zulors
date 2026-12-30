import {createHmac} from 'node:crypto';
import {readFile} from 'node:fs/promises';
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

    const page = await browser.newPage();
    page.on('pageerror',e=>console.log(e.message.slice(0,120)));
    await page.context().route('https://sandbox.nowpayments.io/**',route=>route.fulfill({body:'simulated hosted checkout'}));
    await page.goto(origin+'/__nowpayments-test/login');
    await page.goto(origin+'/wallet?action=deposit');
    await page.locator('label').filter({has:page.locator('input[value="nowpayments"]')}).click({timeout:15000});
    await page.locator('input[inputmode="decimal"]').first().fill('20');
    await expect(page.locator('dl[aria-live="polite"] dd')).toHaveText(['USD 20.00','USD 0.00','USD 20.00']);
    console.log('USD preview passed');
    const deposit=page.waitForResponse(r=>new URL(r.url()).pathname==='/api/wallet/deposit');
    await page.getByRole('dialog').getByRole('button',{name:'Continue',exact:true}).click();
    assert.equal((await deposit).ok(),true);
    const invoice=JSON.parse(await readFile(scratch+'/issued.json','utf8'));
    assert.equal(invoice.price_amount,20);
    assert.equal(new URL(invoice.success_url).origin,origin);
    await page.goto(invoice.success_url, { waitUntil: 'domcontentloaded' });
    const dialog = page.getByRole('dialog');
    await expect(dialog.getByText(/Waiting for payment verification/)).toBeVisible({ timeout: 15000 });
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
    await expect(dialog.getByText(/0\.00000001 usdtbsc/i)).toBeVisible({ timeout: 18000 });
    await notify('finished', '19.97837595');
    await notify('finished', '19.97837595');
    await expect(dialog.getByText(/19\.97837595 usdtbsc/i)).toHaveCount(2, { timeout: 18000 });
    await expect(dialog.getByText('Completed', { exact: true })).toBeVisible();
    await dialog.getByRole('button', { name: 'Close', exact: true }).first().click();
    await expect(page).toHaveURL(url => !url.searchParams.has('np_order'));
    const ledger = await page.evaluate(async () => Object.values((await (await fetch('/api/wallet/transactions')).json()).data).flat());
    assert.equal(ledger.length, 1);
    assert.equal(ledger[0].status.key, 'completed');
    assert.equal(Number(ledger[0].amount.raw), 20);
    console.log('Open receipt, precise shortfall, duplicate signed events and one USD 20 ledger row passed.');
} catch (error) {
    console.error(output.slice(-350));
    throw error;
} finally {
    await browser?.close();
    server.kill();
    await rm(scratch, { recursive: true, force: true });
}
