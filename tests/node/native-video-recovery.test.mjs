import test from 'node:test';
import assert from 'node:assert/strict';
import { createNativeVideoRecoveryGuard } from '../../resources/js/spa/kernel/services/media/native-video-recovery.js';

test('slow native startup keeps its request and extends the deadline when buffering progresses', () => {
	let clock = 0;
	let end = 0;
	const video = { networkState: 2, readyState: 0, currentTime: 0, buffered: { length: 1, end: () => end } };
	const guard = createNativeVideoRecoveryGuard(() => clock);
	assert.equal(guard.shouldWait(video), true);
	clock = 5000;
	assert.equal(guard.shouldWait(video), true);
	clock = 14000;
	video.readyState = 1;
	end = 0.5;
	assert.equal(guard.shouldWait(video), true);
	clock = 20000;
	assert.equal(guard.shouldWait(video), true);
	clock = 30000;
	assert.equal(guard.shouldWait(video), false);
});

test('stuck requests expire, while data saver connections get a longer deadline', () => {
	let clock = 0;
	const guard = createNativeVideoRecoveryGuard(() => clock);
	const video = { networkState: 2, readyState: 0, currentTime: 0 };
	guard.shouldWait(video, true);
	clock = 16000;
	assert.equal(guard.shouldWait(video), false);
	assert.equal(guard.shouldWait(video, true), true);
	clock = 31000;
	assert.equal(guard.shouldWait(video, true), false);
	guard.reset();
	assert.equal(guard.shouldWait(video), true);
	assert.equal(guard.shouldWait({ ...video, error: { code: 4 } }), false);
	assert.equal(guard.shouldWait({ ...video, networkState: 3 }), false);
});
