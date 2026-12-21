import assert from 'node:assert/strict';
import test from 'node:test';
import { createReelWatchClock } from '../../resources/js/spa/kernel/services/media/reel-watch-clock.js';

test('Reels count video progress and exclude buffering, hidden time and seeks', () => {
    let time = 0;
    const video = { currentTime: 0, duration: 10, paused: false };
    const clock = createReelWatchClock(() => time);
    clock.resume(video);
    time = 500;
    video.currentTime = 0.5;
    assert.deepEqual(clock.sample(video, true), { watchedMs: 500, looped: false });

    time = 2500;
    assert.equal(clock.sample(video, true).watchedMs, 0);
    video.currentTime = 0.7;
    assert.equal(clock.sample(video, false).watchedMs, 0);
    video.currentTime = 3;
    assert.equal(clock.sample(video, true).watchedMs, 0);
    time = 2600;
    video.currentTime = 7;
    assert.equal(clock.sample(video, true).watchedMs, 0);
});

test('a natural loop counts only the played portion across the boundary', () => {
    let time = 0;
    const video = { currentTime: 9.9, duration: 10, paused: false };
    const clock = createReelWatchClock(() => time);
    clock.resume(video);
    time = 200;
    video.currentTime = 0.1;
    const result = clock.sample(video, true);
    assert.ok(Math.abs(result.watchedMs - 200) < 0.001);
    assert.equal(result.looped, true);
});
