import assert from 'node:assert/strict';
import test from 'node:test';
import { formatReelCount } from '../../resources/js/spa/kernel/services/media/reel-count.js';

test('Reel engagement counts remain compact for large counts and legacy responses', () => {
    assert.equal(formatReelCount(0), '0');
    assert.equal(formatReelCount(1234), '1.2K');
    assert.equal(formatReelCount({ raw: 123456789, formatted: '123,456,789' }), '123.5M');
    assert.equal(formatReelCount({ formatted: '1,200,000,000' }), '1.2B');
    assert.equal(formatReelCount({ formatted: '10.4M' }), '10.4M');
    assert.equal(formatReelCount(-20), '0');
    assert.equal(formatReelCount(null), '0');
});
