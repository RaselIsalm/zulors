import assert from 'node:assert/strict';
import { test } from 'node:test';
import { createReelEntryPlayback } from '../../resources/js/spa/kernel/services/media/reel-entry-playback.js';
import {
	normalizeReelPlaybackState,
	resolveReelEntryPosition,
} from '../../resources/js/spa/kernel/services/media/reel-playback-handoff.js';

function fixture(playResults = [], timeoutMs = 1000) {
	const events = [];
	let attempts = 0;
	let current = true;
	const video = {
		currentTime: 3,
		readyState: 4,
		paused: true,
		seeking: false,
		muted: false,
		async play() {
			const error = playResults[attempts++];
			if(error) throw new DOMException(error, error);
			this.paused = false;
		},
		pause() {
			this.paused = true;
		},
	};
	const controller = createReelEntryPlayback({
		isCurrent: element => current && element === video,
		onFirstFrame: () => events.push('frame'),
		onStarted: () => events.push('playing'),
		onMutedFallback: () => { video.muted = true; },
		onBlocked: reason => events.push(reason),
		timeoutMs,
	});
	return {
		video,
		events,
		get attempts() { return attempts; },
		play: () => controller.play(video, () => {}),
		observe: time => controller.observe(video, time),
		cancel() {
			current = false;
			controller.cancel();
		},
	};
}

test('a normalized handoff retains the short Home position and sound state through the store', () => {
	const feed = normalizeReelPlaybackState({ mediaId: 8, currentTime: 3.27, muted: false });
	const entry = normalizeReelPlaybackState({ ...feed, fromHome: true });
	assert.equal(entry.entryPosition, 3.27);
	assert.equal(entry.currentTime, 0);
	assert.equal(entry.muted, false);
	assert.equal(entry.fromHome, true);
	assert.equal(resolveReelEntryPosition(16, 14), 13.9);
	assert.equal(normalizeReelPlaybackState({ currentTime: 14, ended: true }).entryPosition, 0);
	assert.equal(normalizeReelPlaybackState({ currentTime: Infinity }).entryPosition, 0);
});

test('shares a pending play across media events and waits for motion before reporting success', async () => {
	const qa = fixture();
	qa.play();
	qa.play();
	await Promise.resolve();
	qa.observe(3);
	assert.equal(qa.attempts, 1);
	assert.deepEqual(qa.events, []);
	qa.observe(3.04);
	assert.deepEqual(qa.events, ['frame', 'playing']);
});

test('retries a startup AbortError and accepts one direct Play after repeated aborts', async () => {
	const qa = fixture(['AbortError', 'AbortError']);
	qa.play();
	await new Promise(resolve => setImmediate(resolve));
	assert.equal(qa.attempts, 2);
	assert.deepEqual(qa.events, ['AbortError']);
	qa.play();
	await Promise.resolve();
	qa.observe(3.05);
	assert.deepEqual(qa.events, ['AbortError', 'frame', 'playing']);
});

test('retries a policy rejection muted and cancels stale callbacks on navigation', async () => {
	const qa = fixture(['NotAllowedError']);
	qa.play();
	await new Promise(resolve => setImmediate(resolve));
	assert.equal(qa.attempts, 2);
	assert.equal(qa.video.muted, true);
	qa.cancel();
	qa.observe(3.05);
	assert.deepEqual(qa.events, []);
});

test('retries a playable frozen frame once before surfacing Play', async () => {
	const qa = fixture([], 5);
	qa.play();
	await new Promise(resolve => setTimeout(resolve, 35));
	assert.equal(qa.attempts, 2);
	assert.deepEqual(qa.events, ['no_progress']);
});

test('retries startup when the buffer drops below the first decodable frame', async (t) => {
	t.mock.timers.enable({ apis: ['setTimeout'] });
	const qa = fixture([], 10);
	qa.play();
	qa.video.readyState = 1;
	t.mock.timers.tick(10);
	assert.equal(qa.attempts, 2);
	qa.video.readyState = 3;
	await Promise.resolve();
	qa.observe(3.04);
	assert.deepEqual(qa.events, ['frame', 'playing']);
});

test('reports a persistent startup stall after one retry, even with an empty buffer', (t) => {
	t.mock.timers.enable({ apis: ['setTimeout'] });
	const qa = fixture([], 5);
	qa.video.readyState = 1;
	qa.play();
	t.mock.timers.tick(5);
	t.mock.timers.tick(5);
	assert.equal(qa.attempts, 2);
	assert.deepEqual(qa.events, ['no_progress']);
});
