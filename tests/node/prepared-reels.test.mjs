import assert from 'node:assert/strict';
import test from 'node:test';
import { createPreparedReelsCache, mergePreparedReels } from '../../resources/js/spa/kernel/services/feed-session/prepared-reels.js';

const page = id => ({ data: { data: [{ id }], meta: { feed: { session_id: `session-${id}`, next_cursor: `cursor-${id}` } } } });

test('Home entry adopts the same in-flight prepared request and cursor', async () => {
    const cache = createPreparedReelsCache();
    let resolve;
    const warm = cache.request('viewer:seed', () => new Promise(done => { resolve = done; }), { speculative: true });
    await Promise.resolve();
    const entry = cache.request('viewer:seed', () => assert.fail('duplicate entry request'));
    assert.equal(warm, entry);
    assert.equal(await cache.request('viewer:other', () => assert.fail('active entry was superseded'), { speculative: true }), null);
    resolve(page(4));
    assert.deepEqual(await entry, page(4));
    assert.deepEqual(cache.take('viewer:seed'), page(4));
    assert.equal(cache.peek('viewer:seed'), null);
});

test('preparations are bounded, can expire and are discarded on scope changes', async () => {
    const cache = createPreparedReelsCache({ ttl: 25, limit: 2 });
    await cache.request('viewer:1', () => page(1));
    await cache.request('viewer:2', () => page(2));
    await cache.request('viewer:3', () => page(3));
    assert.equal(cache.peek('viewer:1'), null);
    assert.deepEqual(cache.peek('viewer:3'), page(3));
    cache.clear();
    assert.equal(cache.peek('viewer:3'), null);
    await cache.request('viewer:4', () => page(4));
    await new Promise(resolve => setTimeout(resolve, 30));
    assert.equal(cache.peek('viewer:4'), null);
});

test('prepared posts retain the tapped post and never duplicate an existing card', () => {
    const tapped = { id: 1, content: 'Home post' };
    assert.deepEqual(mergePreparedReels([tapped, { id: 2 }], [{ id: '1' }, { id: 3 }, { id: 2 }]), [tapped, { id: 2 }, { id: 3 }]);
});
