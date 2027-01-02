import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import { mkdtemp, rm, writeFile } from 'node:fs/promises';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { chromium, expect } from '@playwright/test';

const socket = createServer();
await new Promise(resolve => socket.listen(0, '127.0.0.1', resolve));
const port = socket.address().port;
await new Promise(resolve => socket.close(resolve));
const origin = 'http://127.0.0.1:' + port;
const scratch = await mkdtemp(path.join(tmpdir(), 'zulors-card-browser-'));
const database = path.join(scratch, 'testing.sqlite');
await writeFile(database, '');
const env = { ...process.env, APP_ENV: 'testing', APP_URL: origin, APP_KEY: 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
    DB_CONNECTION: 'sqlite', DB_DATABASE: database, AD_BUILDER_TEST_DIR: scratch, BROADCAST_CONNECTION: 'null',
    CACHE_STORE: 'array', SESSION_DRIVER: 'file', QUEUE_CONNECTION: 'sync', MAIL_MAILER: 'array',
    BACKUP_EMAIL: 'tests@example.test', MAIL_FROM_ADDRESS: 'tests@example.test' };
execFileSync('php', ['tests/browser/binance-setup.php'], { env, stdio: 'inherit' });
const server = spawn('php', ['-d', 'memory_limit=512M', '-S', '127.0.0.1:' + port, '-t', 'public', 'tests/browser/binance-router.php'],
    { env, stdio: ['ignore', 'ignore', 'pipe'] });
let output = '';
server.stderr.on('data', chunk => { output += chunk; });
let browser;
const mockCard = { id: 'a85a8915-049a-447e-8c4f-e9f2fad483b9', nickname: 'Subscriptions', status: 'active',
    last_four: '1234', name_on_card: 'A longer cardholder name for narrow screens', brand: 'VISA',
    provider_mode: 'test', company: true, purpose: 'business', limit_cents: 500000, interval: 'MONTHLY', fee_cents: 100, replace_available: false };
try {
    await expect.poll(async () => { try { return (await fetch(origin + '/up')).status; } catch { return 0; } }).toBe(200);
    browser = await chromium.launch({ executablePath: process.env.AD_TEST_CHROMIUM || undefined });
    for (const width of (process.env.VIRTUAL_CARD_TEST_WIDTH ? [Number(process.env.VIRTUAL_CARD_TEST_WIDTH)] : [320, 360, 390, 430, 768, 1024, 1440])) {
        const directReveal = width !== 1024;
        const mobile = width < 1024;
        const page = await browser.newPage({ timezoneId: 'Asia/Dhaka', viewport: { width, height: width === 430 ? 932 : 900 },
            ...(mobile ? { isMobile: true, hasTouch: true, userAgent: 'Mozilla/5.0 (Linux; Android 14; Pixel 7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Mobile Safari/537.36' } : {}) });
        const backToWallet = async () => {
            const arrow = page.getByRole('button', { name: 'Go back', exact: true });
            await expect(arrow).toHaveCount(1);
            await arrow.click();
            await expect(page).toHaveURL(origin + '/wallet');
        };
        const theme = width === 390 || width === 1024 ? 'dark' : 'light';
        const reduced = width === 320;
        await page.emulateMedia({ reducedMotion: reduced ? 'reduce' : 'no-preference' });
        await page.addInitScript(() => {
            window.cardTurns = 0;
            document.addEventListener('animationstart', event => {
                if (event.target.matches('.issuing .face')) window.cardTurns++;
            });
        });
        let draft, savedBilling;
        let ordering = false;
        let liveCheckout = false;
        let eligible = true;
        let available = 2000;
        let fee = 100;
        const checkout = width <= 430 || width === 1440;
        const closedFee = width === 430 ? 100 : 250;
        const closedPrice = width === 430 ? '$1.00' : '$2.50';
        const reserved = [390, 1440].includes(width);
        const linked = width === 430;
        let budget = 0;
        let cards = [];
        let createRequests = 0;
        let prefetchCompleted = 0;
        let requestedReveals = 0;
        let readsUntilActive = 0;
        await page.route('**/api/wallet/virtual-cards**', async route => {
            const url = new URL(route.request().url());
            const pathname = url.pathname.replace('/api/wallet/virtual-cards', '');
            const method = route.request().method();
            let data;
            if (method === 'GET' && (!pathname || pathname === '/')) {
                if (readsUntilActive > 0 && --readsUntilActive === 0) cards[0].status = 'active';
                const blocker = !eligible ? 'access_restricted' : ordering && available < fee ? 'balance_low' : null;
                data = { cards, funding: reserved ? 'reserved' : linked ? 'linked' : 'remote', ordering, eligible_wallet: true, eligible_member: eligible, order_blocker: blocker, order_message: eligible ? null : 'Card access is restricted.', provider_mode: ordering && !liveCheckout ? 'test' : 'live',
                    billing_defaults: { name: 'Test User', country: 'BD', line1: '1 Test Road' }, countries: { BD: 'Bangladesh', US: 'United States' }, draft, fee_cents: ordering ? fee : closedFee, max_limit_cents: 500000,
                    max_cards: 1, used_slots: cards.filter(card => !['closed', 'expired', 'failed'].includes(card.status)).length, available_cents: ordering ? available : 40320, needs_holder: false };
            } else if (pathname.endsWith('/draft')) {
                const { billing, nickname } = route.request().postDataJSON();
                if (billing.postcode === 'bad') {
                    return route.fulfill({ status: 422, json: { errors: { 'billing.postcode': ['Enter a 4-digit postcode for Bangladesh.'] } } });
                }
                assert.equal(billing.postcode, '1205');
                if (reserved) {
                    budget = route.request().postDataJSON().budget_cents;
                    assert.equal(budget, 500);
                }
                if (linked) assert.equal(route.request().postDataJSON().budget_cents, undefined);
                draft = data = { provider_mode: 'test', budget_cents: budget, request_id: 'review-id', nickname: nickname || billing.name, billing, fee_cents: 100, limit_cents: 500000 };
            } else if (method === 'POST' && (!pathname || pathname === '/')) {
                createRequests++;
                assert.deepEqual(route.request().postDataJSON(), { request_id: 'review-id' });
                savedBilling = draft.billing;
                cards = [{ ...mockCard, id: createRequests > 1 ? 'new-card-id' : mockCard.id, reserved,
                    replace_available: reserved, nickname: draft.nickname, status: width === 360 ? 'active' : 'processing' }];
                available -= draft.fee_cents + budget;
                draft = null;
                readsUntilActive = width === 360 ? 0 : 2;
                data = cards[0];
            } else if (pathname.endsWith('/move')) {
                const input = route.request().postDataJSON();
                assert.equal(input.direction, 'add');
                assert.equal(input.amount_cents, 225);
                assert.equal(input.current_password, 'test-password');
                assert.match(input.request_id, /^[0-9a-f-]{36}$/);
                budget += input.amount_cents;
                available -= input.amount_cents;
                data = { phase: 'done' };
            } else if (pathname.endsWith('/activity')) {
                data = { items: [{ id: 'purchase-1', merchant: 'Sandbox shop', status: 'CLEARED', currency: 'USD', amount_cents: 200,
                    occurred_at: '2026-12-31 01:23:45', debited_cents: 200, credited_cents: 0 },
                    { id: 'aud-decline', merchant: 'PAYPAL', status: 'DECLINED', occurred_at: '2027-01-01 12:30:45',
                        details: { failure_reason: 'CURRENCY_NOT_ALLOWED', billing_amounts: { currency: 'AUD', total_declined: '1' } } }], has_more: false };
            } else if (pathname.endsWith('/status')) {
                const action = route.request().postDataJSON().action;
                if (action === 'reorder') {
                    assert.deepEqual(route.request().postDataJSON(), {
                        action, confirm: true, quoted_fee: 100, current_password: 'test-password', replacement_acknowledged: true,
                    });
                    available += budget;
                    budget = 0;
                }
                cards[0].status = { reorder: 'closed', freeze: 'inactive', unfreeze: 'active', cancel: 'closed' }[action];
                data = cards[0];
            } else if (pathname.endsWith('/reveal')) {
                const prefetch = route.request().postDataJSON().prefetch === true;
                assert.deepEqual(route.request().postDataJSON(), prefetch ? { prefetch: true } : {});
                if (!prefetch) requestedReveals++;
                if (directReveal) await new Promise(resolve => setTimeout(resolve, 700));
                data = prefetch && !directReveal ? { kind: 'unavailable' } : directReveal
                    ? { kind: 'direct', number: '4000000000001234', cvv: '123', expiry_month: 12, expiry_year: 2035,
                        expires_at: new Date(Date.now() + 60000).toISOString() }
                    : { url: 'https://airwallex.com/issuing/pci/v2/card/details#fake-token', expires_at: new Date(Date.now() + 60000).toISOString() };
            } else {
                data = { ...cards[0], resets_at: '2027-01-01T00:00:00Z', remaining_cents: 499800,
                    budget_cents: budget, available_cents: available, spendable_cents: cards[0].status === 'active' ? (budget || available) : 0, billing: savedBilling };
            }
            await route.fulfill({ json: { data } });
            if (pathname.endsWith('/reveal') && route.request().postDataJSON().prefetch === true) prefetchCompleted++;
        });
        await page.route('https://airwallex.com/issuing/pci/**', route => route.fulfill({ body: 'Isolated secure view fixture' }));
        await page.goto(origin + '/__binance-test/login/owner');
        await page.goto(origin + '/switch-theme/' + theme, { referer: origin + '/wallet' });
        await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
        const entry = page.getByRole('button', { name: /^Virtual cards/ });
        await expect(entry).toBeVisible();
        const walletWidth = await page.evaluate(() => document.documentElement.scrollWidth);
        await entry.click();
        await expect(page.getByRole('heading', { name: 'Virtual cards', exact: true })).toBeVisible();
        const offer = page.locator('section[aria-labelledby="virtual-cards-title"]');
        const face = offer.locator('.face:not(.back)');
        await expect(offer.getByText('Card design · Free', { exact: true })).toBeVisible();
        await expect(offer.getByText(/Standard edition/i)).toHaveCount(0);
        await expect(face).toContainText('Zulors');
        await expect(face).toContainText('Test User');
        await expect(offer.locator('.face.back')).toHaveCount(0);
        const preview = await face.boundingBox();
        const panel = await offer.boundingBox();
        assert(Math.abs(preview.height / preview.width - 1.586) < 0.01);
        assert(Math.abs(preview.x + preview.width / 2 - panel.x - panel.width / 2) < 2);
        await expect(offer.getByText('$403.20', { exact: true })).toBeVisible();
        await expect(offer.getByText('One-time card fee', { exact: true })).toBeVisible();
        await expect(offer.getByText(closedPrice, { exact: true })).toBeVisible();
        await expect(offer.getByText('Monthly spending limit', { exact: true })).toBeVisible();
        await expect(offer.getByText('$5,000.00', { exact: true })).toBeVisible();
        const closed = offer.getByRole('button', { name: 'Apply for card · ' + closedPrice, exact: true });
        await expect(closed).toBeInViewport();
        await expect(closed).toBeDisabled();
        await expect(closed).toHaveAccessibleDescription(/New card orders are paused for everyone/);
        if (process.env.CARD_SCREENSHOTS) await page.screenshot({ path: path.join(process.env.CARD_SCREENSHOTS, 'closed-' + width + '.png') });
        assert.equal(createRequests, 0);
        if (width === 430) {
            await offer.getByRole('button', { name: 'Hide balance' }).click();
            await expect(offer.getByText('$403.20', { exact: true })).toHaveCount(0);
            await page.reload();
            await expect(offer.getByText('$403.20', { exact: true })).toHaveCount(0);
            await offer.getByRole('button', { name: 'Show balance' }).click();
            await expect(offer.getByText('$403.20', { exact: true })).toBeVisible();
        }
        if (width === 430) {
            await page.goto(origin + '/wallet?action=virtual-cards');
            await expect(page.getByRole('heading', { name: 'Virtual cards', exact: true })).toBeVisible();
        }
        await backToWallet();
        ordering = true;
        if (width === 430) {
            eligible = false;
            await entry.click();
            await expect(offer.getByRole('button', { name: /^Apply for card/ })).toBeDisabled();
            await expect(offer.getByText('Card access is restricted.')).toBeVisible();
            await backToWallet();
            eligible = true;
            liveCheckout = true;
            available = 0;
            await entry.click();
            const applyLive = offer.getByRole('button', { name: 'Apply for card · $1.00', exact: true });
            await expect(applyLive).toBeEnabled();
            await expect(applyLive).toHaveAccessibleDescription(/need \$1.00 more/);
            await applyLive.click();
            const deposit = page.getByRole('dialog');
            await expect(deposit.getByText(/need \$1.00 more/)).toBeVisible();
            await expect(deposit.getByText('Deposit money', { exact: true })).toBeVisible();
            assert.equal(createRequests, 0);
            available = 99;
            await deposit.getByRole('button', { name: 'Cancel', exact: true }).click();
            await expect(applyLive).toHaveAccessibleDescription(/need \$0.01 more/);
            available = 100;
            await applyLive.click();
            await expect(page.getByRole('dialog').getByLabel('Full name')).toBeVisible();
            await page.getByRole('dialog').getByRole('button', { name: 'Close', exact: true }).last().click();
            assert.equal(createRequests, 0);
            await backToWallet();
            liveCheckout = false;
            for (const [price, funds, enabled] of [[100, 99, false], [100, 100, true], [0, 0, true]]) {
                fee = price;
                available = funds;
                await entry.click();
                const apply = offer.getByRole('button', { name: 'Apply for card · ' + (price ? '$1.00' : 'Free'), exact: true });
                await expect(apply).toBeEnabled({ enabled });
                if (!price) {
                    await apply.click();
                    await expect(page.getByRole('button', { name: 'Order free card' })).toBeEnabled();
                    await page.getByRole('dialog').getByRole('button', { name: 'Close', exact: true }).last().click();
                }
                await backToWallet();
            }
            available = 2000;
            fee = 100;
        }
        if (!checkout) cards = [{ ...mockCard }];
        await entry.click();
        if (checkout) {
            await expect(offer.getByText('$1.00', { exact: true })).toBeVisible();
            if (process.env.CARD_SCREENSHOTS) await page.screenshot({ path: path.join(process.env.CARD_SCREENSHOTS, 'apply-' + width + '.png') });
            await page.getByRole('button', { name: 'Apply for card · $1.00', exact: true }).click();
            const form = page.getByRole('dialog');
            await expect(form.getByText(/Standard edition/i)).toHaveCount(0);
            if (reserved) await form.getByLabel(/Initial card budget/).fill('5');
            if (linked) await expect(form.getByLabel(/Initial card budget/)).toHaveCount(0);
            await expect(form.getByLabel('Full name')).toHaveValue('Test User');
            await expect(form.getByLabel('Full name')).not.toBeEditable();
            await expect(form.getByLabel('Country or region')).toHaveValue('BD');
            await expect(form.getByLabel('Address line 1')).toHaveValue('1 Test Road');
            await form.getByLabel('Address line 1').fill('1 Test Road');
            await form.getByLabel('State or province').selectOption('Dhaka');
            await form.getByRole('textbox', { name: 'City' }).fill('Dhaka');
            const postcode = form.locator('[autocomplete="postal-code"]');
            if (width === 430 || width === 1440) {
                await postcode.fill('bad');
                await form.getByRole('button', { name: 'Pay $1.00', exact: true }).click();
                await expect(postcode).toBeFocused();
                await expect(postcode).toHaveAccessibleDescription('Enter a 4-digit postcode for Bangladesh.');
                await expect(form.getByRole('alert')).toBeInViewport();
                assert.equal(createRequests, 0);
                if (process.env.CARD_SCREENSHOTS) await page.screenshot({ path: path.join(process.env.CARD_SCREENSHOTS, 'validation-' + width + '.png') });
            }
            await postcode.fill('1205');
            await expect(form.getByText('One-time card fee: $1.00', { exact: true })).toBeVisible();
            await expect(form.getByText(reserved ? 'Wallet available after fee and reservation · $14.00' : 'Available after the fee: $19.00', { exact: true })).toBeVisible();
            if (process.env.CARD_SCREENSHOTS) await page.screenshot({ path: path.join(process.env.CARD_SCREENSHOTS, 'review-' + width + '.png') });
            await form.getByRole('button', { name: 'Pay $1.00', exact: true }).click();
            await expect(page.getByRole('button', { name: 'View details' })).toBeEnabled({ timeout: 15000 });
            assert.equal(createRequests, 1);
        }
        await expect(offer.getByText('Available sandbox balance · ' + (reserved ? '$14.00' : checkout ? '$19.00' : '$20.00'))).toBeVisible();
        await expect(offer.getByRole('progressbar')).toHaveAttribute('value', '200');
        await expect(offer.getByText('<0.1%', { exact: true })).toBeVisible();
        await expect.poll(async () => {
            const bounds = await face.boundingBox();
            return bounds.width / bounds.height;
        }).toBeCloseTo(1.586, 2);
        const expectedTurns = checkout && !reduced ? 1 : 0;
        assert.equal(await page.evaluate(() => window.cardTurns), expectedTurns);
        if (process.env.CARD_SCREENSHOTS) {
            await offer.locator('header').evaluate(el => el.scrollIntoView({ block: 'start', behavior: 'instant' }));
            await page.screenshot({ path: path.join(process.env.CARD_SCREENSHOTS, 'card-' + width + '.png'), fullPage: true });
        }
        if (reserved) {
            await offer.getByRole('button', { name: 'Move funds' }).click();
            const move = page.getByRole('dialog');
            await move.getByLabel('Amount (USD)').fill('2.25');
            await move.getByLabel('Your current password').fill('test-password');
            await move.getByRole('button', { name: 'Move funds' }).click();
            await expect(offer.getByText('Reserved for this card · $7.25')).toBeVisible();
            await expect(offer.getByText('Available sandbox balance · $11.75')).toBeVisible();
        }
        if (width === 430) {
            await offer.getByRole('button', { name: 'Filter', exact: true }).click();
            const filter = page.getByRole('dialog');
            await filter.getByLabel('Merchant').fill('Sandbox');
            await filter.getByRole('combobox').selectOption('CLEARED');
            const filtered = page.waitForRequest(request => {
                const url = new URL(request.url());
                return url.pathname.endsWith('/activity') && url.searchParams.get('search') === 'Sandbox'
                    && url.searchParams.get('status') === 'CLEARED';
            });
            await filter.getByRole('button', { name: 'Filter', exact: true }).click();
            await filtered;
        }
        await expect(page.getByRole('button', { name: /PAYPAL/ })).toContainText(/AUD.*1[.,]00/);
        await page.getByRole('button', { name: /PAYPAL/ }).click();
        await expect(page.getByRole('dialog').getByText(/No money was taken/)).toBeVisible();
        await page.keyboard.press('Escape');
        await page.getByRole('button', { name: /Sandbox shop/ }).click();
        await expect(page.getByText(/Card transaction ID.*purchase-1/)).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(page.getByText('•••• 1234').first()).toBeVisible();
        await page.getByRole('button', { name: 'Manage card', exact: true }).click();
        await expect(page.getByRole('button', { name: 'Close card to replace' })).toBeVisible();
        if (!reserved) await expect(page.getByRole('button', { name: 'Close card to replace' })).toBeDisabled();
        await expect(page.getByRole('button', { name: 'Spending controls' })).toHaveCount(0);
        await expect(page.getByRole('dialog').getByRole('button', { name: 'Transactions' })).toHaveCount(0);
        await page.getByRole('button', { name: 'Freeze card', exact: true }).click();
        await expect(page.getByText(/Frozen/)).toBeVisible();
        await expect(offer.getByText('$0.00', { exact: true })).toBeVisible();
        await expect(page.getByRole('button', { name: 'View details' })).toBeDisabled();
        await expect(page.locator('.card-lock')).toBeVisible();
        const beforeUnfreezePrefetch = prefetchCompleted;
        await page.getByRole('button', { name: 'Manage card', exact: true }).click();
        await page.getByRole('button', { name: 'Unfreeze card', exact: true }).click();
        await page.getByLabel('Your current password').fill('test-password');
        await page.getByRole('dialog').getByRole('button', { name: 'Unfreeze card', exact: true }).click();
        await expect(page.getByRole('button', { name: 'View details' })).toBeEnabled();
        await expect(page.locator('.card-lock')).toHaveCount(0);
        if (directReveal) await expect.poll(() => prefetchCompleted).toBeGreaterThan(beforeUnfreezePrefetch);
        assert.equal(await page.evaluate(() => window.cardTurns), expectedTurns);
        await page.getByRole('button', { name: 'View details' }).click();
        if (directReveal) {
            await expect(page.locator('.card-stage.flipped')).toHaveCount(1, { timeout: 300 });
            await expect(page.locator('.loading-cover, .loading-spinner')).toHaveCount(0);
            assert.equal(requestedReveals, 0, 'The ready card details should be reused without a second request');
            await expect(page.getByText('•••• •••• •••• ••••')).toHaveCount(0);
            await expect(page.getByText('4000 0000 0000 1234')).toBeVisible();
            await expect(page.getByText('Card details', { exact: true })).toHaveCSS('font-weight', '400');
            assert(await page.locator('.card-stage').evaluate(el => {
                const front = el.querySelector('.face:not(.back)');
                const back = el.querySelector('.face.back');
                return getComputedStyle(front).backgroundImage === getComputedStyle(back).backgroundImage
                    && getComputedStyle(front).color === getComputedStyle(back).color;
            }));
            await expect(page.getByText('12 / 2035')).toBeVisible();
            await expect(page.getByText('123', { exact: true })).toBeVisible();
            await page.context().grantPermissions(['clipboard-read', 'clipboard-write'], { origin });
            await page.getByRole('button', { name: 'Copy card number' }).click();
            await expect(page.getByText('Copied to clipboard')).toBeVisible();
            assert(await page.locator('.card-stage').evaluate(el => el.scrollWidth <= el.clientWidth + 1));
            await page.getByRole('button', { name: 'Hide details' }).click();
            await expect(page.getByText('4000 0000 0000 1234')).toHaveCount(0);
        } else {
            await expect(page.locator('iframe[title="Airwallex secure card details"]')).toBeVisible();
            await page.keyboard.press('Escape');
            await expect(page.locator('iframe[title="Airwallex secure card details"]')).toHaveCount(0);
        }
        await expect(page.getByText(/^Resets .*2027.*6:00/)).toBeVisible();
        const layout = await page.evaluate(() => {
            const panel = document.getElementById('virtual-cards-title').closest('section');
            const panelBounds = panel.getBoundingClientRect();
            const overflow = [...panel.querySelectorAll('*')].filter(element => {
                const bounds = element.getBoundingClientRect();
                return bounds.width > 0 && bounds.right > panelBounds.right + 1;
            }).map(element => element.tagName + '.' + element.className);
            return { width: innerWidth, pageWidth: document.documentElement.scrollWidth,
                cardRight: panelBounds.right, overflow: overflow.slice(0, 8) };
        });
        assert(layout.cardRight <= layout.width + 1 && !layout.overflow.length, JSON.stringify(layout));
        assert(layout.pageWidth <= Math.max(layout.width, walletWidth) + 1, JSON.stringify({ ...layout, walletWidth }));
        await page.getByRole('button', { name: 'Manage card', exact: true }).click();
        if (reserved) {
            const dialog = page.getByRole('dialog');
            await dialog.getByRole('button', { name: 'Close card to replace' }).click();
            await expect(dialog.getByText(/permanently closes.*1234.*\$1.00/)).toBeVisible();
            await dialog.getByLabel('Your current password').fill('test-password');
            await expect(dialog.getByRole('button', { name: 'Close and review new order' })).toBeDisabled();
            await dialog.getByRole('checkbox', { name: /before a replacement is ordered/ }).check();
            await dialog.getByRole('button', { name: 'Close and review new order' }).click();
            await expect(dialog.getByLabel('Full name')).toHaveValue('Test User');
            assert.equal(createRequests, 1);
            await dialog.getByLabel(/Initial card budget/).fill('5');
            await dialog.getByRole('button', { name: 'Pay $1.00', exact: true }).click();
            await expect(page.getByRole('button', { name: 'View details' })).toBeEnabled({ timeout: 15000 });
            assert.equal(createRequests, 2);
            assert.equal(cards[0].id, 'new-card-id');
            await page.getByRole('button', { name: 'Manage card', exact: true }).click();
        }
        await page.getByRole('button', { name: 'Cancel card', exact: true }).click();
        await expect(page.getByText(/Permanently cancel the card ending in 1234/)).toBeVisible();
        await page.getByLabel('Your current password').fill('test-password');
        await page.getByRole('dialog').getByRole('button', { name: 'Cancel card', exact: true }).click();
        await expect(page.getByText(/Cancelled/)).toBeVisible();
        await expect(offer.getByRole('button', { name: 'Apply for card · $1.00', exact: true })).toBeEnabled();
        await expect(page.locator(".card-lock")).toBeVisible();
        await backToWallet();
        await expect(page.getByRole('button', { name: /^Deposit money/ })).toBeVisible();
        cards = [{ ...mockCard }, { ...mockCard, id: '4f11dc98-b2a7-48cd-b785-f15c0258ea0c', nickname: 'Backup', last_four: '5678' }];
        await page.goto(origin + '/wallet?action=virtual-cards');
        const picker = page.getByRole('button', { name: /Choose a card.*Subscriptions/ });
        await picker.click();
        const chooser = page.getByRole('dialog', { name: 'Choose a card' });
        await expect(chooser.getByRole('heading', { name: 'Choose a card' })).toBeVisible();
        await expect(chooser.getByRole('button', { name: /Subscriptions/ })).toHaveAttribute('aria-pressed', 'true');
        const bounds = await chooser.locator('[id^="headlessui-dialog-panel"]').boundingBox();
        assert(bounds && bounds.x >= 0 && bounds.x + bounds.width <= width + 1);
        assert(Math.abs(bounds.y + bounds.height / 2 - (width === 430 ? 932 : 900) / 2) < 30, 'Card chooser should be centered');
        await chooser.getByRole('button', { name: /Backup/ }).click();
        await expect(chooser).toHaveCount(0);
        await expect(page.getByRole('button', { name: /Choose a card.*Backup/ })).toBeVisible();
        await page.getByRole('button', { name: /Choose a card.*Backup/ }).click();
        await page.keyboard.press('Escape');
        await expect(page.getByRole('dialog')).toHaveCount(0);
        console.log('Virtual Cards flow passed at ' + width + 'px');
        await page.close();
    }
    const admin = await browser.newPage();
    await admin.goto(origin + '/__binance-test/login/reviewer');
    await admin.goto(origin + '/admin/acquiring/virtual-cards');
    await expect(admin.getByRole('heading', { name: 'Virtual Card settings' })).toBeVisible();
    await expect(admin.getByText('Active for new orders · Test')).toBeVisible();
    for (const label of ['Client ID', 'API Key', 'Login As (optional)', 'Webhook Secret', 'Created By', 'Default Limit Currency']) {
        await expect(admin.getByLabel(label, { exact: false }).first()).toBeVisible();
    }
    await expect(admin.getByRole('checkbox', { name: 'Enable card ordering' })).toBeHidden();
    await admin.getByRole('link', { name: 'Live', exact: true }).click();
    await expect(admin.getByRole('button', { name: 'Save and activate Live' })).toBeVisible();
    await admin.getByText('Ordering, limits and callbacks', { exact: true }).click();
    await expect(admin.getByText(/issuing\/airwallex\/live\/webhook/)).toBeVisible();
    await expect(admin.getByRole('checkbox', { name: 'Enable card ordering' })).not.toBeChecked();
} catch (error) {
    console.error(output.split('\n').slice(-15).join('\n'));
    throw error;
} finally {
    await browser?.close();
    server.kill();
    await rm(scratch, { recursive: true, force: true });
}
