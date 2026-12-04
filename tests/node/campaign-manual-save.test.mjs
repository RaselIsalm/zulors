import assert from 'node:assert/strict';
import test from 'node:test';
import vm from 'node:vm';
import { randomUUID } from 'node:crypto';
import { readFileSync } from 'node:fs';

const source = readFileSync(new URL('../../resources/js/business/ad-builder.js', import.meta.url), 'utf8');

function editor() {
    let factory;
    const calls = [];
    const exits = [];
    const media = { matches: true, addEventListener() {}, removeEventListener() {} };
    vm.runInNewContext(source, {
        window: { addEventListener: (_name, callback) => callback(), matchMedia: () => media, dispatchEvent() {} },
        Alpine: { data: (name, callback) => { if (name === 'adBuilder') factory = callback; } },
        setTimeout, clearTimeout,
        crypto: { randomUUID },
        CustomEvent: class {},
    });

    const component = factory('', {}, false, {
        steps: { 1: ['title', 'placement_flags'], 3: ['content'] },
        limits: { title: 120 },
        messages: { failed: 'Could not save' },
    });
    component.$root = { hasAttribute: () => true, dataset: { draftExitUrl: '/drafts' } };
    component.$nextTick = () => {};
    component.$dispatch = (_name, url) => exits.push(url);
    component.$wire = {
        campaignName: '', formData: { source_type: 'creative', title: '', content: '', placement_flags: ['feed'] },
        savedVersion: 'initial-version', currentStep: 1, completedStep: 0,
        $interceptRequest: () => () => {},
        $call: (action, step, completed, version, mutation, state) => new Promise((resolve, reject) => {
            calls.push({ action, step, completed, version, mutation, state, resolve, reject });
        }),
    };
    component.init();
    return { component, calls, exits };
}

const ack = version => ({ version, saved_at: new Date().toISOString() });

test('changes and steps stay local until Save Draft and edits made during Save remain dirty', async () => {
    const { component, calls } = editor();
    component.$wire.formData.title = 'first';
    component.observeChanges();
    await component.act('nextStep');
    assert.equal(component.visibleStep, 2);
    assert.equal(calls.length, 0);

    const save = component.act('saveDraft');
    assert.equal(calls[0].action, 'saveManualDraft');
    assert.equal(calls[0].step, 2);
    assert.equal(calls[0].state.form.title, 'first');
    component.$wire.formData.content = 'newer content';
    component.observeChanges();
    calls[0].resolve(ack('first-version'));
    await save;
    assert.equal(component.dirty, true);

    const nextSave = component.act('saveDraft');
    assert.equal(calls[1].version, 'first-version');
    assert.equal(calls[1].state.form.content, 'newer content');
    calls[1].resolve(ack('final-version'));
    await nextSave;
    assert.equal(component.dirty, false);
});

test('Save & Exit stays in the editor on failure and retries the same mutation', async () => {
    const { component, calls, exits } = editor();
    component.$wire.campaignName = 'Unsaved campaign';
    component.observeChanges();
    const attempt = component.act('saveAndExit');
    calls[0].reject(new Error('Connection lost'));
    await attempt;
    assert.equal(component.saveFailed, true);
    assert.deepEqual(exits, []);

    const retry = component.act('saveAndExit');
    assert.equal(calls[1].mutation, calls[0].mutation);
    calls[1].resolve(ack('saved-version'));
    await retry;
    assert.deepEqual(exits, ['/drafts']);
});
