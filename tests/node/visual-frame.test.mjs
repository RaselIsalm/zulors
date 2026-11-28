import test from 'node:test';
import assert from 'node:assert/strict';
import { revealAfterDecodedFrame } from '../../resources/js/spa/kernel/services/media/visual-frame.js';

test('waits for a compositor video-frame callback before revealing the player', () => {
    let callback;
    let revealed = 0;
    const video = {
        readyState: 2,
        requestVideoFrameCallback(next) {
            callback = next;
            return 7;
        },
        cancelVideoFrameCallback() {},
    };

    revealAfterDecodedFrame(video, () => revealed++);
    assert.equal(revealed, 0);
    callback();
    assert.equal(revealed, 1);
});

test('does not reveal when a frame callback fires before current frame data is available', () => {
    let callback;
    let revealed = 0;
    const video = {
        readyState: 1,
        requestVideoFrameCallback(next) {
            callback = next;
            return 3;
        },
        cancelVideoFrameCallback() {},
    };

    revealAfterDecodedFrame(video, () => revealed++);
    callback();
    assert.equal(revealed, 0);
});

test('cancels a pending frame callback without revealing', () => {
    let callback;
    let cancelledId = null;
    let revealed = 0;
    const video = {
        readyState: 2,
        requestVideoFrameCallback(next) {
            callback = next;
            return 11;
        },
        cancelVideoFrameCallback(id) {
            cancelledId = id;
        },
    };

    const cancel = revealAfterDecodedFrame(video, () => revealed++);
    cancel();
    callback();
    assert.equal(cancelledId, 11);
    assert.equal(revealed, 0);
});
