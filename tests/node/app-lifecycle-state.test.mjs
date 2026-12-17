import assert from 'node:assert/strict';
import test from 'node:test';

import { installAppLifecycleState } from '../../resources/js/spa/kernel/services/app-lifecycle-state.js';

class FakeEventTarget {
    constructor() {
        this.listeners = new Map();
    }

    addEventListener(name, callback) {
        const listeners = this.listeners.get(name) || [];
        listeners.push(callback);
        this.listeners.set(name, listeners);
    }

    removeEventListener(name, callback) {
        this.listeners.set(name, (this.listeners.get(name) || []).filter((listener) => listener !== callback));
    }

    dispatchEvent(event) {
        for (const callback of this.listeners.get(event.type) || []) callback(event);
        return true;
    }

    dispatch(name, detail = {}) {
        this.dispatchEvent({ type: name, detail });
    }
}

function withLifecycleEnvironment(launchContext, callback, nativeSavedState = null) {
    const previousWindow = Object.getOwnPropertyDescriptor(globalThis, 'window');
    const previousDocument = Object.getOwnPropertyDescriptor(globalThis, 'document');
    const previousCustomEvent = Object.getOwnPropertyDescriptor(globalThis, 'CustomEvent');
    const values = new Map([
        ['zulors.app.lifecycle.v1', JSON.stringify({
            path: '/home',
            scrollX: 7,
            scrollY: 640,
            savedAt: Date.now(),
        })],
    ]);
    const window = new FakeEventTarget();
    const document = new FakeEventTarget();
    const restoredScrolls = [];
    const idleCallbacks = [];
    const rememberedNativeStates = [];
    window.localStorage = {
        getItem: (key) => values.get(key) ?? null,
        setItem: (key, value) => values.set(key, value),
    };
    window.location = { origin: 'https://zulors.com', pathname: '/home', search: '', hash: '' };
    window.scrollX = 0;
    window.scrollY = 0;
    window.scrollTo = (position) => restoredScrolls.push(position);
    window.requestAnimationFrame = (callback) => callback();
    window.requestIdleCallback = (callback) => {
        idleCallbacks.push(callback);
        return idleCallbacks.length;
    };
    window.setTimeout = () => 1;
    window.ZulorsStartup = launchContext ? {
        launchContext: () => launchContext,
        savedLifecycleState: () => JSON.stringify(nativeSavedState),
        rememberLifecycleState: (path, scrollX, scrollY) => rememberedNativeStates.push({ path, scrollX, scrollY }),
    } : undefined;
    document.hidden = false;
    globalThis.window = window;
    globalThis.document = document;
    globalThis.CustomEvent = class CustomEvent {
        constructor(type, options = {}) {
            this.type = type;
            this.detail = options.detail;
        }
    };

    const router = {
        currentRoute: { value: { fullPath: '/home' } },
        afterEach(callback) { this.afterEachCallback = callback; },
    };

    try {
        callback({ window, document, router, restoredScrolls, idleCallbacks, values, rememberedNativeStates });
    }
    finally {
        if (previousWindow) Object.defineProperty(globalThis, 'window', previousWindow);
        else delete globalThis.window;
        if (previousDocument) Object.defineProperty(globalThis, 'document', previousDocument);
        else delete globalThis.document;
        if (previousCustomEvent) Object.defineProperty(globalThis, 'CustomEvent', previousCustomEvent);
        else delete globalThis.CustomEvent;
    }
}

test('native cold Home launch ignores the previous session scroll but restores on a later warm resume', () => {
    withLifecycleEnvironment('cold_home', ({ window, restoredScrolls, router }) => {
        const dispose = installAppLifecycleState(router, 'mobile');
        window.dispatch('pageshow');
        window.dispatch('zulors:startup', { name: 'first_visual_ready' });

        assert.equal(restoredScrolls.length, 0);

        window.dispatch('zulors:app-resume');
        assert.deepEqual(restoredScrolls, [{ left: 7, top: 640, behavior: 'auto' }]);
        dispose();
    });
});

test('task restore applies the native route and scroll after first visual without overwriting it early', () => {
    withLifecycleEnvironment('task_restore', ({ window, restoredScrolls, router, idleCallbacks, values }) => {
        const oldState = values.get('zulors.app.lifecycle.v1');
        const dispose = installAppLifecycleState(router, 'mobile');
        router.afterEachCallback({ fullPath: '/home' });
        idleCallbacks[0]();
        assert.equal(values.get('zulors.app.lifecycle.v1'), oldState);

        window.dispatch('pageshow');
        assert.equal(restoredScrolls.length, 0);
        window.dispatch('zulors:startup', { name: 'first_visual_ready' });

        assert.deepEqual(restoredScrolls, [{ left: 13, top: 880, behavior: 'auto' }]);
        dispose();
    }, {
        route: 'https://zulors.com/home',
        scrollX: 13,
        scrollY: 880,
    });
});

test('native app pause snapshots the current route and scroll synchronously through the bridge', () => {
    withLifecycleEnvironment('cold_home', ({ window, rememberedNativeStates, router }) => {
        window.scrollX = 4;
        window.scrollY = 95;
        const dispose = installAppLifecycleState(router, 'mobile');
        window.dispatch('zulors:app-pause');

        assert.deepEqual(rememberedNativeStates, [{ path: '/home', scrollX: 4, scrollY: 95 }]);
        dispose();
    });
});

test('notification and OAuth cold entries do not inherit scroll from an unrelated prior page', () => {
    for (const context of ['notification', 'oauth']) {
        withLifecycleEnvironment(context, ({ window, restoredScrolls, router }) => {
            const dispose = installAppLifecycleState(router, 'mobile');
            window.dispatch('pageshow');
            window.dispatch('zulors:startup', { name: 'first_visual_ready' });
            assert.equal(restoredScrolls.length, 0, `${context} should start at its target position`);
            dispose();
        });
    }
});

test('browser lifecycle keeps its existing pageshow scroll restoration behavior', () => {
    withLifecycleEnvironment(null, ({ window, restoredScrolls, router }) => {
        const dispose = installAppLifecycleState(router, 'web');
        window.dispatch('pageshow');

        assert.deepEqual(restoredScrolls, [{ left: 7, top: 640, behavior: 'auto' }]);
        dispose();
    });
});
