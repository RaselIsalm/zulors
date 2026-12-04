import assert from 'node:assert/strict';
import test from 'node:test';
import vm from 'node:vm';
import { randomUUID } from 'node:crypto';
import { readFileSync } from 'node:fs';

const source = readFileSync(new URL('../../resources/js/business/ad-builder.js', import.meta.url), 'utf8');

function editor() {
    let factory;
    const calls = [];
    const timers = new Map();
    let nextTimer = 0;
    const media = { matches: true, addEventListener() {}, removeEventListener() {} };
    vm.runInNewContext(source, {
        window: { addEventListener: (_name, callback) => callback(), matchMedia: () => media, dispatchEvent() {} },
        Alpine: { data: (name, callback) => { if (name === 'adBuilder') factory = callback; } },
        navigator: { onLine: true },
        setTimeout: (fn, delay) => { timers.set(++nextTimer, { fn, delay }); return nextTimer; },
        clearTimeout: id => timers.delete(id),
        crypto: { randomUUID },
        CustomEvent: class {},
    });

    const component = factory('', {}, false, {
        steps: { 1: ['title', 'placement_flags'], 3: ['content'] },
        limits: { title: 120 },
        messages: { failed: 'Could not save' },
    });
    component.$root = { hasAttribute: () => true, dataset: {} };
    component.$nextTick = () => {};
    component.$wire = {
        campaignName: '', formData: { source_type: 'creative', title: '', content: '', placement_flags: ['feed'] },
        savedVersion: 'initial-version', currentStep: 1, completedStep: 0,
        $interceptRequest: () => () => {},
    };
    component.sendPatch = patch => new Promise((resolve, reject) => calls.push({ patch, resolve, reject }));
    component.init();
    return { component, calls, timers };
}

const ack = version => ({ version, saved_at: new Date().toISOString() });

test('next step remains available during a save and newer input is still dirty after acknowledgement', async () => {
    const { component, calls, timers } = editor();
    component.$wire.formData.title = 'first';
    component.observeChanges();
    component.$wire.formData.title = 'first and edited';
    component.observeChanges();
    assert.equal(timers.size, 1);
    const timer = [...timers.values()][0];
    assert.equal(timer.delay, 750);
    const inFlight = timer.fn();
    assert.equal(calls[0].patch.body.form.title, 'first and edited');

    await component.act('nextStep');
    assert.equal(component.visibleStep, 2);
    component.$wire.formData.content = 'newer content';
    component.observeChanges();
    calls[0].resolve(ack('first-version'));
    await inFlight;
    assert.equal(component.dirty, true);

    const nextSave = component.act('saveDraft');
    assert.equal(calls[1].patch.body.version, 'first-version');
    assert.deepEqual(Object.keys(calls[1].patch.body.form), ['content']);
    assert.equal(calls[1].patch.body.step, 2);
    calls[1].resolve(ack('final-version'));
    await nextSave;
    assert.equal(component.dirty, false);
});

test('Save & Exit waits for acknowledgement and retries a lost response with the same mutation', async () => {
    const { component, calls } = editor();
    component.$wire.campaignName = 'Unsaved campaign';
    component.observeChanges();
    const flush = component.flushDraft();
    calls[0].reject(new Error('Connection lost'));
    assert.equal(await flush, false);
    assert.equal(component.saveFailed, true);

    const retry = component.flushDraft();
    assert.equal(calls[1].patch.body.mutation, calls[0].patch.body.mutation);
    calls[1].resolve(ack('saved-version'));
    assert.equal(await retry, true);
});
