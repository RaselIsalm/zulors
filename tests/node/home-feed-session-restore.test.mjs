import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import { defaultFeedMeta, extractFeedMeta } from '../../resources/js/spa/kernel/services/feed-session/index.js';

for (const platform of ['mobile', 'desktop']) {
    test(`${platform} Home restores the session bound to its cached pagination cursor`, () => {
        const snapshot = {
            posts: [{id: 17}], timestamp: Date.now(),
            meta: { feed: { session_id: 'saved-session', next_cursor: 'saved-page-two', type: 'for_you' } },
        };
        const context = {
            defineStore: (_name, definition) => () => Object.assign(definition.state(), definition.actions),
            useAuthStore: () => ({ userData: { id: 10 } }),
            readFeedSnapshotSync: () => snapshot,
            filterSeenFeedPosts: (_viewer, posts) => posts,
            warmHomeFeedMedia() {},
            defaultFeedMeta, extractFeedMeta,
            feedSnapshotIdbLimit: 90, feedSnapshotMaxAgeMs: 86400000,
        };
        const source = readFileSync(new URL(`../../resources/js/spa/apps/${platform}/store/timeline/timeline.store.js`, import.meta.url), 'utf8')
            .replace(/^import\s[\s\S]*?;\r?\n/gm, '')
            .replace('export { useTimelineStore };', 'globalThis.makeStore = useTimelineStore;');
        vm.runInNewContext(source, context);
        const store = context.makeStore();
        store.filter.page = 2;
        assert.equal(store.requestFilter().session_id, 'saved-session');
        assert.equal(store.requestFilter().cursor, 'saved-page-two');

        store.applyCachedFeedSnapshot({ ...snapshot, meta: { feed: {
            session_id: 'indexeddb-session', next_cursor: 'indexeddb-page-two',
        } } });
        assert.equal(store.requestFilter().session_id, 'indexeddb-session');
        assert.equal(store.requestFilter().cursor, 'indexeddb-page-two');
    });

    test(`${platform} rolls back page on failed resume and preserves server batch order`, async () => {
        const unavailable = Object.assign(new Error('resume unavailable'), {response: {status: 503}});
        const ctx = {
            defineStore: (_name, definition) => () => Object.assign(definition.state(), definition.actions),
            useAuthStore: () => ({userData: {id: 10}}),
            readFeedSnapshotSync: () => ({posts: [], meta: {}}),
            filterSeenFeedPosts: (_viewer, posts) => posts,
            warmHomeFeedMedia() {}, prefetchTimelineMedia() {},
            defaultFeedMeta, extractFeedMeta, feedSnapshotIdbLimit: 90, feedSnapshotMaxAgeMs: 86400000,
            colibriAPI: () => ({userTimeline: () => ({with: () => ({withSignal: () => ({sendTo: async () => {throw unavailable;}})})})}),
        };
        const source = readFileSync(new URL(`../../resources/js/spa/apps/${platform}/store/timeline/timeline.store.js`, import.meta.url), 'utf8')
            .replace(/^import\s[\s\S]*?;\r?\n/gm, '')
            .replace('export { useTimelineStore };', 'globalThis.makeStore = useTimelineStore;');
        vm.runInNewContext(source, ctx);
        const store = ctx.makeStore();
        store.load = async () => {throw {response: {status: 409}};};
        store.filter.page = 3;
        store.posts = [{id: 8}];
        const session = store.feedSessionId;
        await assert.rejects(store.loadNextPage(), error => error === unavailable);
        assert.equal(store.filter.page, 3);
        assert.equal(store.feedSessionId, session);
        store.update = [{id: 2}, {id: 3}, {id: 8}];
        store.persistFirstPage = () => {};
        store.applyUpdate();
        assert.equal(store.posts.map(p => p.id).join(','), '2,3,8');
    });
}
