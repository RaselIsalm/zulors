import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';

for(const platform of ['mobile', 'desktop']) {
	test(`${platform} Home tap requests the fast-start feed`, async () => {
		const source = await readFile(new URL(`../../resources/js/spa/apps/${platform}/store/timeline/timeline.store.js`, import.meta.url), 'utf8');
		const home = await readFile(new URL(`../../resources/js/spa/apps/${platform}/views/home/HomeIndex.vue`, import.meta.url), 'utf8');

		assert.ok(/fast_start:\s*\['initial',\s*'warm',\s*'home_tap'\]\.includes\(refreshReason\)/.test(source), 'Home tap uses fast-start');
		assert.ok(/refreshReason:\s*'home_tap',\s*attempts:\s*3/.test(home), 'Home tap retries transient feed failures');
	});

	test(`${platform} story rail reloads after a new account becomes authenticated`, async () => {
		const source = await readFile(new URL(`../../resources/js/spa/apps/${platform}/store/stories/stories.store.js`, import.meta.url), 'utf8');
		const scopeChangeHandler = source.match(/window\.addEventListener\('zulors:account-scope-changed',\s*\(event\)\s*=>\s*\{([\s\S]*?)\n\s*\}\);/)?.[1];

		assert.ok(scopeChangeHandler, 'account-scope listener exists');
		assert.ok(/if\s*\(viewerId\)[\s\S]*?currentStore\.fetchStoriesRail\(\)\.catch\(\(\)\s*=>\s*\{\}\)/.test(scopeChangeHandler), 'newly authenticated viewer reloads story rail');
		assert.ok(/retryDelays\s*=\s*\[0,\s*350,\s*900\]/.test(source), 'story rail gives the new session bounded time to reach API requests');
		assert.ok(/serverAuthenticated\)[\s\S]*?\[401,\s*419\]\.includes\(error\?\.response\?\.status\)/.test(source), 'retry is restricted to short-lived auth errors on server-authenticated pages');
	});
}
