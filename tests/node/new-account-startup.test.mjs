import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';

for(const platform of ['mobile', 'desktop']) {
	test(`${platform} Home tap requests the fast-start feed`, async () => {
		const source = await readFile(new URL(`../../resources/js/spa/apps/${platform}/store/timeline/timeline.store.js`, import.meta.url), 'utf8');
		const home = await readFile(new URL(`../../resources/js/spa/apps/${platform}/views/home/HomeIndex.vue`, import.meta.url), 'utf8');

		assert.ok(/fast_start:\s*\['initial',\s*'open',\s*'warm',\s*'return',\s*'home_tap',\s*'pull'\]\.includes\(refreshReason\)/.test(source), 'Home refreshes use the chronological unseen feed');
		assert.ok(/refreshReason:\s*'home_tap',\s*attempts:\s*3/.test(home), 'Home tap retries transient feed failures');
	});

	test(`${platform} story rail reloads after a new account becomes authenticated`, async () => {
		const source = await readFile(new URL(`../../resources/js/spa/apps/${platform}/store/stories/stories.store.js`, import.meta.url), 'utf8');
		const scopeChangeHandler = source.match(/window\.addEventListener\('zulors:account-scope-changed',\s*\(event\)\s*=>\s*\{([\s\S]*?)\n\s*\}\);/)?.[1];

		assert.ok(scopeChangeHandler, 'account-scope listener exists');
		assert.ok(/if\s*\(viewerId\)[\s\S]*?currentStore\.fetchStoriesRail\(\)\.catch\(\(\)\s*=>\s*\{\}\)/.test(scopeChangeHandler), 'newly authenticated viewer reloads story rail');
		assert.ok(/retryDelays\s*=\s*\[0,\s*350,\s*900\]/.test(source), 'story rail gives the new session bounded time to reach API requests');
		assert.ok(/serverAuthenticated\)[\s\S]*?\[401,\s*419,\s*500,\s*502,\s*503,\s*504\]\.includes\(error\.response\.status\)/.test(source), 'retry is restricted to transient errors on server-authenticated pages');
	});
}

test('logout aborts a stalled request so the screen can offer a retry', async () => {
	const { requestSessionLogout } = await import('../../resources/js/spa/kernel/services/session/logout.js');
	let signal;
	await assert.rejects(requestSessionLogout(requestSignal => {
		signal = requestSignal;
		return new Promise(() => {});
	}, 20), /timed out/);
	assert.equal(signal.aborted, true);
});

test('logout requires confirmation or a response that the session is already gone', async () => {
	const { requestSessionLogout } = await import('../../resources/js/spa/kernel/services/session/logout.js');
	await requestSessionLogout(async () => ({ data: { status: 'success' } }));
	await requestSessionLogout(async () => { throw { response: { status: 401 } }; });
	await assert.rejects(requestSessionLogout(async () => ({ data: 'an HTML response' })), /did not confirm/);
	await assert.rejects(requestSessionLogout(async () => { throw new Error('Offline'); }), /Offline/);
});
