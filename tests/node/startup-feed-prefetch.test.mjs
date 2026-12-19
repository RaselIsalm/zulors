import assert from 'node:assert/strict';
import test from 'node:test';
import { fetchStartupFeedPage, takeStartupFeedPrefetch } from '../../resources/js/spa/kernel/services/feed/startup-prefetch.js';

test('Home joins the same account prefetch once and counts a failed prefetch as an attempt', async () => {
    const response = { status: 503, headers: new Headers() };
    const prefetch = { viewerId: '17', controller: new AbortController(), response: Promise.resolve(response) };
    const cancel = new AbortController();
    globalThis.window = { __zulorsBoot: { initialHomeFeed: prefetch } };

    try {
        assert.equal(takeStartupFeedPrefetch(18, cancel.signal), null);
        assert.equal(takeStartupFeedPrefetch(17, cancel.signal), prefetch);
        assert.equal(takeStartupFeedPrefetch(17, cancel.signal), null);

        let networkRequests = 0;
        const request = { getFrom: () => ++networkRequests };
        await assert.rejects(fetchStartupFeedPage(request, { initialPrefetch: prefetch }), { response });
        assert.equal(networkRequests, 0);
        await fetchStartupFeedPage(request, {});
        assert.equal(networkRequests, 1);

        cancel.abort();
        assert.equal(prefetch.controller.signal.aborted, true);
    }
    finally {
        delete globalThis.window;
    }
});
