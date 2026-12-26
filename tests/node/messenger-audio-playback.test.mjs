import assert from 'node:assert/strict';
import test from 'node:test';
import { readFile } from 'node:fs/promises';
import { parse, babelParse } from '@vue/compiler-sfc';
import * as vue from 'vue';
import { createPinia, setActivePinia } from 'pinia';
import { durationObjectToSeconds, resolveMediaDuration } from '../../resources/js/spa/kernel/helpers/media/audio/index.js';

for (const platform of ['desktop', 'mobile']) {
    test(platform + ': selected audio switches to a late compatibility file without autoplaying paused audio', async () => {
        setActivePinia(createPinia());
        const { useAudioStore } = await import('../../resources/js/spa/apps/' + platform + '/store/audio/audio.store.js');
        const store = useAudioStore();
        store.add({ id: 43, source_url: '/original.ogg', extension: 'ogg', metadata: {} }, 'Voice');
        const source = await readFile(new URL('../../resources/js/spa/apps/' + platform + '/components/soundbar/SoundbarPlayer.vue', import.meta.url), 'utf8');
        let script = parse(source).descriptor.script.content;
        const imports = babelParse(script, { sourceType: 'module' }).program.body.filter(node => node.type === 'ImportDeclaration');
        for (const node of [...imports].reverse()) script = script.slice(0, node.start) + script.slice(node.end);
        script = script.replace('export default', 'return');
        const mounted = [], unmounted = [], files = [], listeners = new Map();
        class Howl {
            constructor(options) { this.options = options; this.plays = 0; files.push(this); }
            play() { this.plays++; } pause() {} stop() {} unload() {} duration() { return 3; }
        }
        const bus = { on: (key, callback) => listeners.set(key, callback), off: key => listeners.delete(key) };
        const values = { ...vue, useAudioStore, Howl, Howler: {}, colibriEventBus: bus, audioVisualizer: () => ({}),
            durationObjectToSeconds, resolveMediaDuration, PrimaryIconButton: {},
            onMounted: callback => mounted.push(callback), onUnmounted: callback => unmounted.push(callback) };
        const names = imports.flatMap(node => node.specifiers.map(specifier => specifier.local.name));
        const component = new Function(...names, script)(...names.map(name => values[name]));
        const previousDocument = globalThis.document;
        globalThis.document = { body: { classList: { add() {}, remove() {} } } };
        try {
            const vm = component.setup({});
            if (vm.soundbarVisualizerCanvas) vm.soundbarVisualizerCanvas.value = {};
            mounted.forEach(callback => callback());
            assert.deepEqual(files[0].options.src, ['/original.ogg']);
            const update = listeners.get('messenger-media:updated');
            update({ type: 'audio', relations: { media: { id: 999, playback_url: '/other.mp3' } } });
            assert.equal(files.length, 1, 'another message cannot replace selected audio');
            update({ type: 'audio', relations: { media: { id: 43, source_url: '/original.ogg', playback_url: '/compatible.mp3', metadata: {} } } });
            assert.deepEqual(files[1].options.src, ['/compatible.mp3']);
            assert.deepEqual(files[1].options.format, ['mp3']);
            assert.equal(files[1].plays, 0, 'paused audio stays paused');
            store.updateStateValue('playing', true);
            update({ type: 'audio', relations: { media: { id: 43, source_url: '/original.ogg', playback_url: '/renewed.mp3', metadata: {} } } });
            assert.equal(files[2].plays, 1, 'playing audio resumes after source replacement');
            assert.equal(store.audioData.playback_url, '/renewed.mp3');
            unmounted.forEach(callback => callback());
            assert.equal(listeners.has('messenger-media:updated'), false);
        } finally { globalThis.document = previousDocument; }
    });
}
