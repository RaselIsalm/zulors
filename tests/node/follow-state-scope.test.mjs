import test from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import { readFileSync } from 'node:fs';

test('fresh follow relationships reconcile, pending writes stay optimistic, and accounts remain isolated', async () => {
    const listeners = {};
    let finish;
    const ctx = {
        reactive: value => value,
        window: { __zulorsBoot: { authUserId: 1 }, addEventListener: (key, cb) => listeners[key] = cb,
            dispatchEvent() {} },
        CustomEvent: class {},
        colibriFollow: () => ({ user: () => ({ follow: () => new Promise(resolve => finish = resolve) }) }),
    };
    const source = readFileSync(new URL('../../resources/js/spa/kernel/services/follows/state.js', import.meta.url), 'utf8')
        .replace(/^import .*;\n/gm, '')
        .replace('export { getFollowState, isFollowPending, toggleFollow };',
            'globalThis.api = { getFollowState, isFollowPending, toggleFollow };');
    vm.runInNewContext(source, ctx);
    const state = ctx.api.getFollowState(17, {following: false});
    ctx.api.getFollowState(17, {following: true});
    assert.equal(state.following, true);
    const pending = ctx.api.toggleFollow(17, {following: true});
    assert.equal(state.following, false);
    ctx.api.getFollowState(17, {following: true});
    assert.equal(state.following, false);
    ctx.window.__zulorsBoot.authUserId = 2;
    listeners['zulors:account-scope-changed']();
    const next = ctx.api.getFollowState(17, {following: false});
    assert.notEqual(next, state);
    finish({relationship: {follow: {following: true, requested: false}}});
    assert.equal(await pending, false);
    assert.equal(next.following, false);
});

test('a stale cached relationship cannot reverse a confirmed follow', async () => {
    const ctx = {reactive: value => value, Date,
        window: {__zulorsBoot: {authUserId: 1}, addEventListener() {}, dispatchEvent() {}}, CustomEvent: class {},
        colibriFollow: () => ({user: () => ({follow: async () => ({relationship: {follow: {following: true, observed_at: 200}}})})})};
    const source = readFileSync(new URL('../../resources/js/spa/kernel/services/follows/state.js', import.meta.url), 'utf8')
        .replace(/^import .*;\n/gm, '').replace('export { getFollowState, isFollowPending, toggleFollow };', 'globalThis.api = {getFollowState, toggleFollow};');
    vm.runInNewContext(source, ctx);
    const state = ctx.api.getFollowState(17, {following: false, observed_at: 100});
    assert.equal(await ctx.api.toggleFollow(17), true);
    ctx.api.getFollowState(17, {following: false, observed_at: 100});
    assert.equal(state.following, true);
    ctx.api.getFollowState(17, {following: false, observed_at: 300});
    assert.equal(state.following, false);
});
