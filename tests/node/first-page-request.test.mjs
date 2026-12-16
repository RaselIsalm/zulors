import test from 'node:test';
import assert from 'node:assert/strict';
import { coalesceFirstPageRequest } from '../../resources/js/spa/kernel/services/feed/first-page-request.js';

const deferred = () => {
    let resolve;
    let reject;
    const promise = new Promise((res, rej) => {
        resolve = res;
        reject = rej;
    });
    return { promise, resolve, reject };
};

test('concurrent startup and lifecycle refreshes share one first-page request', async () => {
    const state = { firstPagePromise: null };
    const response = deferred();
    let starts = 0;

    const initial = coalesceFirstPageRequest(state, () => {
        starts++;
        return response.promise;
    });
    const lifecycleRefresh = coalesceFirstPageRequest(state, () => {
        starts++;
        return Promise.resolve('unexpected second request');
    });

    assert.strictEqual(lifecycleRefresh, initial);
    assert.equal(starts, 1);
    response.resolve('feed loaded');
    assert.equal(await initial, 'feed loaded');
    assert.equal(state.firstPagePromise, null);
});

test('explicit retry can replace a first-page request without stale cleanup erasing it', async () => {
    const state = { firstPagePromise: null };
    const initial = deferred();
    const retry = deferred();
    let aborted = 0;

    const initialRequest = coalesceFirstPageRequest(state, () => initial.promise);
    const retryRequest = coalesceFirstPageRequest(state, () => retry.promise, {
        replace: true,
        abortPrevious: () => aborted++,
    });

    assert.equal(aborted, 1);
    assert.notStrictEqual(retryRequest, initialRequest);
    initial.resolve('old response');
    await initialRequest;
    assert.strictEqual(state.firstPagePromise, retryRequest);

    retry.resolve('retry response');
    assert.equal(await retryRequest, 'retry response');
    assert.equal(state.firstPagePromise, null);
});
