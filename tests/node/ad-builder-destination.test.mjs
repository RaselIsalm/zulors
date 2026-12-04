import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import test from 'node:test';

let createBuilder;
vm.runInNewContext(readFileSync(new URL('../../resources/js/business/ad-builder.js', import.meta.url), 'utf8'), {
    Alpine: { data: (name, factory) => { if (name === 'adBuilder') createBuilder = factory; } },
    window: { addEventListener: (_event, callback) => callback(), matchMedia: () => ({ matches: false }) },
});

test('Continue accepts a Messenger destination without a URL for both campaign sources', () => {
    const builder = createBuilder('', {}, false, { limits: { content: 2000, cta: 32, url: 320 } });
    for (const source of ['creative', 'post']) {
        builder.$wire = { formData: {
            source_type: source,
            source_post_id: 10,
            content: 'Campaign caption',
            cta_type: 'SEND_MESSAGE',
            cta_text: 'Send message',
            destination_type: 'zulors_message',
            target_url: null,
        } };
        assert.equal(builder.missingField(3), '');
        builder.$wire.formData.destination_type = 'external_url';
        assert.equal(builder.missingField(3), 'target_url');
    }
});
