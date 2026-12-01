import test from 'node:test';
import assert from 'node:assert/strict';

import {
    chatMediaDisplayRatio,
    chatMediaDurationLabel,
    chatMediaFrameStyle,
    chatMediaSourceRatio,
} from '../../resources/js/spa/kernel/services/media/chat-media-presentation.js';

test('chat media source ratio uses stored dimensions and stable fallback', () => {
    assert.equal(chatMediaSourceRatio({ metadata: { dimensions: { width: 1080, height: 1920 } } }), 0.5625);
    assert.equal(chatMediaSourceRatio({}), 0.8);
});

test('chat media ratios are normalized into the five adaptive buckets', () => {
    assert.equal(chatMediaDisplayRatio({}, 0.5), 9 / 16);
    assert.equal(chatMediaDisplayRatio({}, 0.8), 4 / 5);
    assert.equal(chatMediaDisplayRatio({}, 1), 1);
    assert.equal(chatMediaDisplayRatio({}, 1.33), 4 / 3);
    assert.equal(chatMediaDisplayRatio({}, 1.8), 16 / 9);
});

test('portrait cards remain inside mobile and desktop height boundaries', () => {
    const mobile = chatMediaFrameStyle({}, 'mobile', 9 / 16);
    const desktop = chatMediaFrameStyle({}, 'desktop', 9 / 16);

    assert.equal(mobile.aspectRatio, String(9 / 16));
    assert.equal(mobile.width, 'min(56vw, 214px)');
    assert.equal(desktop.width, '236px');
});

test('duration labels support seconds and structured duration metadata', () => {
    assert.equal(chatMediaDurationLabel({ metadata: { duration_seconds: 62 } }), '1:02');
    assert.equal(chatMediaDurationLabel({ metadata: { duration: { hours: 1, minutes: 2, seconds: 3 } } }), '1:02:03');
});

