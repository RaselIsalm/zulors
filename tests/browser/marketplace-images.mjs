import assert from 'node:assert/strict';
import { spawn, execFileSync } from 'node:child_process';
import { mkdtemp, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { chromium, expect } from '@playwright/test';

const root = path.resolve(import.meta.dirname, '../..');
const scratch = await mkdtemp(path.join(tmpdir(), 'zulors-market-images-'));
const port = Number(process.env.MARKET_IMAGE_TEST_PORT || 8797);
const origin = `http://127.0.0.1:${port}`;
await writeFile(path.join(scratch, 'testing.sqlite'), '');
const env = { ...process.env, APP_ENV: 'testing', APP_KEY: 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=', APP_URL: origin,
    DB_CONNECTION: 'sqlite', DB_DATABASE: path.join(scratch, 'testing.sqlite'), AD_BUILDER_TEST_DIR: scratch,
    BROADCAST_CONNECTION: 'null', CACHE_STORE: 'array', SESSION_DRIVER: 'file', QUEUE_CONNECTION: 'sync',
    R2_TEMP_ENABLED: 'false', R2_FINAL_ENABLED: 'false', PUBLIC_DISK_ROUND_ROBIN: 'true', MAIL_MAILER: 'array', BACKUP_EMAIL: 'tests@example.test', MAIL_FROM_ADDRESS: 'tests@example.test' };
execFileSync('php', ['tests/browser/ad-builder-setup.php'], { cwd: root, env, stdio: 'pipe' });
const server = spawn('php', ['-d', 'upload_max_filesize=32M', '-d', 'post_max_size=35M', '-S', `127.0.0.1:${port}`, '-t', 'public', 'tests/browser/marketplace-images-router.php'], { cwd: root, env, stdio: ['ignore', 'pipe', 'pipe'] });
let log = '';
server.stderr.on('data', chunk => { log += chunk; });
let browser;
try {
    for (let i = 0; i < 80; i++) {
        try { if ((await fetch(`${origin}/up`)).ok) break; } catch {}
        await new Promise(resolve => setTimeout(resolve, 250));
    }
    browser = await chromium.launch(process.env.CHROME_EXECUTABLE ? { executablePath: process.env.CHROME_EXECUTABLE } : {});
    const page = await browser.newPage({ viewport: { width: 430, height: 932 } });
    page.on('pageerror', error => console.error('Browser error:', error.message));
    page.on('response', async response => { if (response.status() >= 400 && response.url().includes('/business/market/')) console.log('HTTP', response.status(), new URL(response.url()).pathname); });
    await page.goto(`${origin}/__market-images/start`);
    const { id } = JSON.parse(await page.locator('body').innerText());
    await page.goto(`${origin}/business/market/create`);
    const input = page.locator('input[type=file][multiple]');
    const picker = page.getByRole('button', { name: 'Select Image' });
    const cards = page.locator('[data-image-state]');
    const ready = page.locator('[data-image-state=ready]');
    await expect(picker).toBeEnabled({ timeout: 20000 });
    const photo = await page.evaluate(() => {
        const canvas = document.createElement('canvas'); canvas.width = 300; canvas.height = 300;
        const ctx = canvas.getContext('2d'); ctx.fillStyle = '#88aadd'; ctx.fillRect(0, 0, 300, 300);
        return canvas.toDataURL('image/png').split(',')[1];
    });
    const files = Array.from({ length: 7 }, (_, i) => ({ name: `photo-${i}.png`, mimeType: 'image/png', buffer: Buffer.from(photo, 'base64') }));
    let fail = true;
    await page.route(`**/business/market/${id}/images/*/*`, async route => {
        if (route.request().method() === 'POST') {
            await new Promise(resolve => setTimeout(resolve, 900));
            if (fail) {
                fail = false;
                await route.fulfill({ status: 503, contentType: 'application/json', body: JSON.stringify({ message: 'Temporary connection error' }) });
                return;
            }
        }
        await route.continue().catch(() => {});
    });
    await input.setInputFiles(files.slice(0, 4));
    await expect(cards).toHaveCount(4);
    await expect(picker).toBeEnabled();
    await input.setInputFiles(files.slice(4, 6));
    await expect(cards).toHaveCount(6);
    await cards.last().getByRole('button', { name: 'Remove image' }).click();
    await expect(cards).toHaveCount(5);
    const failed = page.locator('[data-image-state=failed]');
    await expect(failed).toHaveCount(1, { timeout: 30000 });
    await failed.getByRole('button', { name: 'Retry image upload' }).click();
    await expect(ready).toHaveCount(5, { timeout: 45000 });
    console.log('Multiple selection, immediate remove and retry passed');
    await page.reload();
    await expect(ready).toHaveCount(5, { timeout: 20000 });
    await input.setInputFiles([files[6]]);
    await expect(cards).toHaveCount(6);
    await page.getByRole('button', { name: 'Create product' }).click();
    await expect(page).toHaveURL(/\/business\/market(?:\?.*)?$/, { timeout: 45000 });
    console.log('Resume after refresh and save during upload passed');
    await page.goto(`${origin}/business/market/${id}/edit`);
    await expect(ready).toHaveCount(6, { timeout: 20000 });
    await cards.first().getByRole('button', { name: 'Remove image' }).click();
    await expect(cards).toHaveCount(5);
    await page.getByRole('button', { name: 'Cancel', exact: true }).click();
    await expect(page).toHaveURL(/\/business\/market(?:\?.*)?$/, { timeout: 20000 });
    await page.goto(`${origin}/business/market/${id}/edit`);
    await expect(ready).toHaveCount(6, { timeout: 20000 });
    for (const width of [360, 430, 768, 1280, 1440]) {
        await page.setViewportSize({ width, height: 932 });
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 4), `overflow at ${width}`);
    }
    await page.goto(`${origin}/switch-theme/dark`);
    await page.goto(`${origin}/business/market/${id}/edit`);
    await expect(ready).toHaveCount(6, { timeout: 20000 });
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
    console.log('Edit cancellation, responsive gallery and dark theme passed');
    const largePhoto = await page.evaluate(() => {
        const canvas = document.createElement('canvas'); canvas.width = 1400; canvas.height = 1400;
        const ctx = canvas.getContext('2d'); const pixels = ctx.createImageData(1400, 1400);
        for (let i = 0; i < pixels.data.length; i += 4) {
            pixels.data[i] = Math.random() * 256; pixels.data[i + 1] = Math.random() * 256;
            pixels.data[i + 2] = Math.random() * 256; pixels.data[i + 3] = 255;
        }
        ctx.putImageData(pixels, 0, 0);
        return canvas.toDataURL('image/png').split(',')[1];
    });
    const largeBuffer = Buffer.from(largePhoto, 'base64');
    assert.ok(largeBuffer.length > 2 * 1024 * 1024);
    await input.setInputFiles([{ name: 'large-photo.png', mimeType: 'image/png', buffer: largeBuffer }]);
    await expect(ready).toHaveCount(7, { timeout: 45000 });
    await page.unrouteAll({ behavior: 'wait' });
    for (const count of [3, 10, 30]) {
        const batch = Array.from({ length: count }, (_, i) => ({ name: `stress-${count}-${i}.png`, mimeType: 'image/png', buffer: Buffer.from(photo, 'base64') }));
        const expected = await cards.count() + count;
        await input.setInputFiles(batch);
        await expect(cards).toHaveCount(expected);
        await expect(ready).toHaveCount(expected, { timeout: 90000 });
    }
    await expect(ready).toHaveCount(50);
    await page.getByRole('button', { name: 'Cancel', exact: true }).click();
    await expect(page).toHaveURL(/\/business\/market(?:\?.*)?$/, { timeout: 30000 });
    await page.goto(`${origin}/business/market/${id}/edit`);
    await expect(ready).toHaveCount(6, { timeout: 20000 });
    console.log('Large photo, 10/20/50 ready images and staged gallery cleanup passed');

} catch (error) {
    console.error(log.slice(-5000));
    throw error;
} finally {
    await browser?.close(); server.kill();
}
