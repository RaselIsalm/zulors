import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { parse, babelParse } from '@vue/compiler-sfc';

for (const variant of ['desktop', 'mobile']) {
    test(variant + ': incoming call notifications attach when realtime starts after the host mounts', async () => {
        const source = await readFile(new URL('../../resources/js/spa/apps/' + variant + '/components/calls/' + variant[0].toUpperCase() + variant.slice(1) + 'CallExperienceHost.vue', import.meta.url), 'utf8');
        let script = parse(source).descriptor.script.content;
        const imports = babelParse(script, { sourceType: 'module' }).program.body.filter(node => node.type === 'ImportDeclaration');
        for (const node of [...imports].reverse()) script = script.slice(0, node.start) + script.slice(node.end);
        const mounted = [], unmounted = [], watches = [], handled = [], bindings = [];
        const auth = { userData: { id: 1 } };
        const calls = { isVisible: false, handleNotification: data => handled.push(data),
            bootstrapFromRouteOrCurrentCall: async () => {}, reconcileActiveCall: async () => {} };
        const fakeWindow = new EventTarget(), fakeDocument = new EventTarget();
        const dependencies = { defineComponent: value => value, onMounted: fn => mounted.push(fn), onUnmounted: fn => unmounted.push(fn),
            watch: (getter, callback) => watches.push(callback), useRoute: () => ({ name: 'messenger_chat', params: { chat_id: 'qa' }, query: {} }),
            useAuthStore: () => auth, useCallStore: () => calls, BRD: { getChannel: (_, [id]) => 'user.' + id }, CallOverlay: {} };
        const names = imports.flatMap(node => node.specifiers.map(specifier => specifier.local.name));
        const component = new Function(...names, 'window', 'document', script.replace('export default', 'return'))(...names.map(name => dependencies[name]), fakeWindow, fakeDocument);
        component.setup(); mounted.forEach(fn => fn());
        assert.equal(bindings.length, 0);
        fakeWindow.ColibriBRD = { private: name => {
            const channel = { name, notification: callback => { channel.callback = callback; },
                stopListeningForNotification: () => { channel.detached = true; } };
            bindings.push(channel); return channel;
        } };
        const event = new Event('colibri:ws-status'); event.detail = { connected: true };
        fakeWindow.dispatchEvent(event);
        assert.equal(bindings[0].name, 'user.1');
        bindings[0].callback({ type: 'call.notification', data: { call_uuid: 'qa-call' } });
        assert.deepEqual(handled, [{ call_uuid: 'qa-call' }]);
        auth.userData = { id: 2 };
        bindings[0].callback({ type: 'call.notification', data: { call_uuid: 'old-account' } });
        assert.equal(handled.length, 1, 'old-account notifications are ignored');
        watches[0]();
        assert.equal(bindings[0].detached, true);
        assert.equal(bindings[1].name, 'user.2');
        unmounted.forEach(fn => fn());
        assert.equal(bindings[1].detached, true);
    });
}
