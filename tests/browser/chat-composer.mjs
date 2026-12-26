import assert from 'node:assert/strict';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { createServer } from 'vite';
import vue from '@vitejs/plugin-vue';
import tailwindcss from '@tailwindcss/vite';
import { chromium, webkit } from '@playwright/test';

const root = fileURLToPath(new URL('../../', import.meta.url));
const server = await createServer({
    configFile: false, envFile: false, root,
    plugins: [vue(), tailwindcss()],
    resolve: { alias: {
        '@': path.join(root, 'resources/js/spa'),
        '@M': path.join(root, 'resources/js/spa/apps/mobile'),
        '@D': path.join(root, 'resources/js/spa/apps/desktop'),
    } },
    server: { host: '127.0.0.1', port: 0, hmr: false },
});

await server.listen();
const origin = `http://127.0.0.1:${server.httpServer.address().port}`;
let browser;
try {
    browser = process.env.COMPOSER_WEBKIT === '1'
        ? await webkit.launch() : await chromium.launch({ channel: process.env.CI ? undefined : 'chrome' });
    for (const platform of ['mobile', 'desktop']) {
        const page = await browser.newPage({ viewport: { width: platform === 'mobile' ? 390 : 1280, height: 844 } });
        await page.route('**/api/**', route => route.fulfill({ json: { data: {} } }));
        await page.goto(`${origin}/tests/browser/media-publications.html?platform=${platform}&kind=chat`);
        await page.waitForFunction(() => window.publicationTest);
        const field = page.locator('textarea.chat-composer-field');
        await field.waitFor();
        const measure = () => field.evaluate(element => {
            const box = element.getBoundingClientRect();
            const pill = element.closest('.chat-composer-pill');
            const outer = pill.getBoundingClientRect();
            return {
                height: box.height, scrollHeight: element.scrollHeight,
                overflow: getComputedStyle(element).overflowY,
                fieldWidth: box.width, width: outer.width, left: outer.left, right: outer.right,
                buttons: [...pill.querySelectorAll('button')].filter(button => button.getBoundingClientRect().width > 0).map(button => {
                    const rect = button.getBoundingClientRect();
                    return { width: rect.width, bottom: outer.bottom - rect.bottom,
                        inside: rect.left >= outer.left && rect.right <= outer.right };
                }),
            };
        });
        const checkLayout = async () => {
            const layout = await measure();
            assert.ok(layout.fieldWidth >= 100, `${platform} input remains usable`);
            assert.ok(layout.left >= 0 && layout.right <= page.viewportSize().width, JSON.stringify(layout));
            assert.ok(layout.buttons.every(button => button.inside && button.width > 16 && button.bottom < 12), JSON.stringify(layout));
            return layout;
        };
        assert.equal((await checkLayout()).height, 40, `${platform} empty field is one line`);
        await field.fill('hello');
        await page.waitForTimeout(100);
        assert.equal((await checkLayout()).height, 40);
        await field.fill('first line\nsecond line\nthird line');
        await page.waitForTimeout(100);
        const multiline = await checkLayout();
        assert.ok(multiline.height > 40 && multiline.height < 132, JSON.stringify(multiline));
        await field.fill('Long message\n'.repeat(30));
        await page.waitForTimeout(100);
        assert.equal((await checkLayout()).height, 132);
        assert.equal((await measure()).overflow, 'auto');
        await field.evaluate(element => { element.scrollTop = element.scrollHeight; });
        assert.ok(await field.evaluate(element => element.scrollTop > 0), 'long text scrolls inside the field');
        await field.fill('x'.repeat(1800));
        await page.setViewportSize({ width: 320, height: 400 });
        await page.waitForTimeout(100);
        assert.equal((await checkLayout()).height, 132);
        await field.fill('');
        await page.waitForTimeout(100);
        assert.equal((await checkLayout()).height, 40, 'clearing restores compact height');
        // A recorder temporarily replaces the textarea, then restores it.
        await page.evaluate(() => {
            window.publicationTest.vm.$options.components.AudioRecorder = { render: () => null };
            window.publicationTest.vm.state.audioRecorder.open = true;
        });
        await field.waitFor({ state: 'detached' });
        await page.evaluate(() => { window.publicationTest.vm.state.audioRecorder.open = false; });
        await field.waitFor();
        assert.equal((await checkLayout()).height, 40);
        console.log(`${platform}: compact, multiline, capped scroll, unbroken text, narrow keyboard viewport and recorder return passed`);
        await page.close();
    }
} finally {
    await browser?.close();
    await server.close();
}
