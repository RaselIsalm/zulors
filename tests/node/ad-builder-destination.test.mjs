import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import test from 'node:test';

let createBuilder;
vm.runInNewContext(readFileSync(new URL('../../resources/js/business/ad-builder.js', import.meta.url), 'utf8'), {
    Alpine: { data: (name, factory) => { if (name === 'adBuilder') createBuilder = factory; } },
    window: { addEventListener: (_event, callback) => callback(), matchMedia: () => ({ matches: false }) },
});

test('native Messenger destination clears the URL and selects its CTA for both campaign sources', () => {
    const builder = createBuilder(false, { ctas: { SEND_MESSAGE: 'Send message' } });
    builder.markDirty = () => {};

    for (const source of ['creative', 'post']) {
        const formData = {
            source_type: source,
            source_post_id: 10,
            content: 'Campaign caption',
            cta_type: 'VISIT_WEBSITE',
            cta_text: 'Visit website',
            destination_type: 'external_url',
            target_url: 'https://example.test',
        };
        builder.$wire = { formData, $set(path, value) {
            this.formData[path.replace(/^formData\./, '')] = value;
        } };

        builder.setDestination('zulors_message');

        assert.equal(builder.$wire.formData.destination_type, 'zulors_message');
        assert.equal(builder.$wire.formData.target_url, null);
        assert.equal(builder.$wire.formData.cta_type, 'SEND_MESSAGE');
        assert.equal(builder.$wire.formData.cta_text, 'Send message');
    }
});
