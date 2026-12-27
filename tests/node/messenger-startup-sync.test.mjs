import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';

for (const delayedAuth of [false, true]) {
    test('Messenger starts realtime before deferred paint, auth ' + (delayedAuth ? 'arriving later' : 'available at mount'), async () => {
        let script = await readFile(new URL('../../resources/js/spa/kernel/vue/composables/chat/use-messenger-sync.js', import.meta.url), 'utf8');
        script = script.replace(/^import .*;\n/gm, '').replace(/^export function /gm, 'function ');
        const mounted = [], unmounted = [], watches = [], events = [];
        let connections = 0;
        const fakeWindow = new EventTarget(), fakeDocument = new EventTarget();
        fakeDocument.visibilityState = 'visible';
        const channel = { listen: event => events.push(event), stopListening() {} };
        const ensureRealtimeConnection = () => {
            connections++;
            fakeWindow.ColibriBRD = { private: name => { assert.equal(name, 'App.Models.User.7'); return channel; } };
        };
        const chat = { inboxStore: { syncUnreadState: async () => {} }, flushPendingTextMessages: async () => {},
            syncChatChanges: async () => {}, resetForViewer() {} };
        const useSync = new Function('BRD', 'onMounted', 'onBeforeUnmount', 'watch', 'ensureRealtimeConnection', 'window', 'document',
            script + '\nreturn useMessengerSync;')({}, fn => mounted.push(fn), fn => unmounted.push(fn),
            (_, callback) => { watches.push(callback); return () => {}; }, ensureRealtimeConnection, fakeWindow, fakeDocument);
        const auth = { userData: delayedAuth ? null : { id: 7 } };
        useSync(auth, chat);
        try {
            mounted.forEach(fn => fn());
            if (delayedAuth) {
                assert.equal(connections, 0);
                auth.userData = { id: 7 }; watches[0]();
            }
            assert.equal(connections, 1);
            assert.deepEqual(events, ['.chat.changed', '.chat.typing']);
        } finally { unmounted.forEach(fn => fn()); }
    });
}
