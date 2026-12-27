import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';

test('notifications bind when sockets arrive after mount and detach the prior viewer', async () => {
    const source = (await readFile(new URL('../../resources/js/spa/kernel/vue/composables/notifications/use-viewer-notifications.js', import.meta.url), 'utf8'))
        .replace(/^import .*;\n/gm, '').replace('export function', 'function');
    const mounted = [], unmounted = [], watched = [], subscriptions = [], received = [];
    const window = new EventTarget();
    const auth = { userData: { id: 7 } };
    const use = new Function('watch','onMounted','onUnmounted','window', source+';return useViewerNotifications;')(
        (_read, callback) => { watched.push(callback); return () => {}; }, fn => mounted.push(fn), fn => unmounted.push(fn), window);
    use(auth, event => received.push(event));
    mounted.forEach(fn => fn());
    assert.equal(subscriptions.length, 0);
    window.ColibriBRD = { private: name => ({
        notification(listener) { subscriptions.push({name,listener,detached:false}); },
        stopListeningForNotification(listener) { subscriptions.find(row=>row.listener===listener).detached=true; }
    }) };
    const connect = () => { const event = new Event('colibri:ws-status'); event.detail={connected:true}; window.dispatchEvent(event); };
    connect(); connect();
    assert.equal(subscriptions.length, 1);
    subscriptions[0].listener('viewer7');
    auth.userData={id:8}; watched[0]();
    subscriptions[0].listener('stale-viewer7');
    subscriptions[1].listener('viewer8');
    assert.deepEqual(received, ['viewer7','viewer8']);
    assert.equal(subscriptions[0].detached,true);
    unmounted.forEach(fn=>fn());
    assert.equal(subscriptions[1].detached,true);
});
