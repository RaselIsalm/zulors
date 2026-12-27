import assert from 'node:assert/strict';
import test from 'node:test';
import { createReelsNavigation, leaveReels } from '../../resources/js/spa/kernel/services/reels-navigation.js';

function createRouter(name = 'home_index') {
    const pushes = [];
    return {
        currentRoute: { value: { name } },
        options: { history: { state: { back: null } } },
        pushes,
        backs: 0,
        push(to) { pushes.push(to); return Promise.resolve(); },
        back() { this.backs++; },
    };
}

test('every primary discovery entry opens Reels without waiting for warmup', async () => {
    for (const name of ['home_index', 'profile_posts', 'explore_posts', 'explore_people']) {
        const router = createRouter(name);
        let release;
        const navigation = createReelsNavigation(router, () => new Promise(resolve => { release = resolve; }));
        await navigation.navigate();
        assert.deepEqual(router.pushes, [{ name: 'explore_reels' }], name);
        release();
        await navigation.warm();
    }
});

test('reselecting an active or seeded Reel preserves the entire route and never warms or navigates', async () => {
    for (const hash of ['', 'seeded-reel']) {
        const router = createRouter('explore_reels');
        router.currentRoute.value = { name: 'explore_reels', params: { hash_id: hash }, query: { ad_id: '42' } };
        const original = router.currentRoute.value;
        let warmed = 0;
        const navigation = createReelsNavigation(router, () => { warmed++; });
        await navigation.warm();
        await navigation.navigate();
        await navigation.navigate();
        assert.equal(warmed, 0);
        assert.deepEqual(router.pushes, []);
        assert.equal(router.currentRoute.value, original);
    }
});

test('rapid taps share one pending route navigation and one warmup', async () => {
    const router = createRouter();
    let finish;
    router.push = to => { router.pushes.push(to); return new Promise(resolve => { finish = resolve; }); };
    let warmed = 0;
    const navigation = createReelsNavigation(router, () => { warmed++; });
    const first = navigation.navigate();
    assert.equal(navigation.navigate(), first);
    assert.equal(navigation.navigate(), first);
    finish();
    await first;
    assert.equal(warmed, 1);
    assert.equal(router.pushes.length, 1);
});

test('prefetch failure does not block entry and failed navigation can be retried', async () => {
    const router = createRouter();
    let attempts = 0;
    router.push = to => {
        router.pushes.push(to);
        return ++attempts === 1 ? Promise.reject(new Error('Temporary chunk failure')) : Promise.resolve();
    };
    const navigation = createReelsNavigation(router, () => Promise.reject(new Error('Offline')));
    await navigation.navigate();
    await navigation.navigate();
    assert.equal(attempts, 2);
    await navigation.warm();
});

test('desktop modified clicks retain native new-tab behavior', () => {
    const router = createRouter();
    const navigation = createReelsNavigation(router, () => {});
    for (const extra of [{ ctrlKey: true }, { metaKey: true }, { shiftKey: true }, { button: 1 }, { defaultPrevented: true }, { currentTarget: { getAttribute: () => '_blank' } }]) {
        navigation.navigate({ preventDefault: () => assert.fail('Native click was intercepted'), ...extra });
    }
    assert.equal(router.pushes.length, 0);
});

test('leaving Reels returns to the real previous page or Home on a direct entry', async () => {
    const router = createRouter('explore_reels');
    await leaveReels(router);
    assert.deepEqual(router.pushes, [{ name: 'home_index' }]);
    router.options.history.state.back = '/@viewer/posts';
    leaveReels(router);
    assert.equal(router.backs, 1);
    assert.equal(router.pushes.length, 1);
});

test('Android native Back uses Home for a direct Reel and history for an in-app Reel', async () => {
    const previousWindow = globalThis.window;
    try {
        for (const direct of [true, false]) {
            globalThis.window = {};
            const { installNativeBackBridge } = await import(`../../resources/js/spa/apps/mobile/core/services/native-back/index.js?reels-direct=${direct}`);
            const router = createRouter();
            let onRoute;
            router.afterEach = callback => { onRoute = callback; };
            installNativeBackBridge(router);
            if (!direct) onRoute({ name: 'profile_posts', fullPath: '/@viewer/posts' });
            router.currentRoute.value = { name: 'explore_reels', fullPath: '/explore/reels/seeded-reel' };
            onRoute(router.currentRoute.value);
            assert.equal(window.ZulorsNativeBack.handle(), true);
            assert.deepEqual(router.pushes, direct ? [{ name: 'home_index' }] : []);
            assert.equal(router.backs, direct ? 0 : 1);
        }
    } finally {
        if (previousWindow === undefined) delete globalThis.window;
        else globalThis.window = previousWindow;
    }
});
