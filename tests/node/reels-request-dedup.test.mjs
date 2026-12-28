import assert from 'node:assert/strict';
import test from 'node:test';
import { clearReelsRequestDedupe, dedupeReelsRequest, reelsRequestKey } from '../../resources/js/spa/kernel/services/feed-session/reels-request-dedup.js';

test('identical Reel session requests share one promise and one execution', async () => {
    clearReelsRequestDedupe();
    const filter = { type: 'reels', session_id: 'session-1', page: 1, reels_resume_ids: [3, 1] };
    const key = reelsRequestKey(filter, 'feed');
    let executions = 0;
    const request = () => {
        executions++;
        return Promise.resolve({ data: { data: [{ id: 1 }] } });
    };

    const [first, second] = await Promise.all([
        dedupeReelsRequest(key, request),
        dedupeReelsRequest(reelsRequestKey({ ...filter, reels_resume_ids: [1, 3] }, 'feed'), request),
    ]);

    assert.equal(executions, 1);
    assert.deepEqual(first, second);
});

test('different Reel sessions never share a response', async () => {
    clearReelsRequestDedupe();
    let executions = 0;
    const request = async () => ({ value: ++executions });

    const first = await dedupeReelsRequest(reelsRequestKey({ session_id: 'a' }), request);
    const second = await dedupeReelsRequest(reelsRequestKey({ session_id: 'b' }), request);

    assert.deepEqual(first, { value: 1 });
    assert.deepEqual(second, { value: 2 });
});
