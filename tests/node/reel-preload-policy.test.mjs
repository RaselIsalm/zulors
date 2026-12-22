import test from 'node:test';
import assert from 'node:assert/strict';
import Hls from 'hls.js';
import { getReelCacheWarmupShortEdge } from '../../resources/js/spa/kernel/services/media/reel-preload-policy.js';

test('speculative cache downloads stay on a network-appropriate startup rung', () => {
    assert.equal(getReelCacheWarmupShortEdge({ profile: 'very_slow', downlinkMbps: .4 }), 180);
    assert.equal(getReelCacheWarmupShortEdge({ profile: 'slow', downlinkMbps: .9 }), 240);
    assert.equal(getReelCacheWarmupShortEdge({ profile: 'fast', downlinkMbps: 10 }), 360);
    assert.equal(getReelCacheWarmupShortEdge({ profile: 'fast', saveData: true }), 180);
});

import { applyReelPreloadPolicy, applyReelStartupQualityPolicy, createReelStartupQualityPromoter, getPreferredReelLevelIndex, getReelBufferedAheadSeconds, getReelPlaybackStartupPolicy, getReelPreloadPolicy, getReelQualityPromotionLevelIndex, getRequiredStartupBufferSeconds, getSustainableReelLevelIndex } from '../../resources/js/spa/kernel/services/media/reel-preload-policy.js';

test('an HLS segment with an initial timestamp offset is ready on the next swipe', () => {
	const buffered = { length: 1, start: () => 0.021333, end: () => 2.021333 };
	assert.ok(Math.abs(getReelBufferedAheadSeconds({ currentTime: 0, buffered }) - 2) < 0.000001);
	assert.equal(getReelBufferedAheadSeconds({ currentTime: 5, buffered }), 0);
	assert.equal(getReelBufferedAheadSeconds({ currentTime: 0, buffered: { ...buffered, start: () => 1 } }), 0);
});

test('startup buffer target is capped to the remaining duration of short videos', () => {
	assert.equal(getRequiredStartupBufferSeconds(3, 0), 0.75);
	assert.equal(getRequiredStartupBufferSeconds(60, 2), 0.75);
	assert.equal(getRequiredStartupBufferSeconds(60, 58), 0.75);
	assert.equal(getRequiredStartupBufferSeconds(Number.POSITIVE_INFINITY, 0), 0.75);
});

test('the next reel preloads one network-appropriate segment then keeps its buffer bounded', () => {
    assert.deepEqual(getReelPreloadPolicy({
        isNext: true,
        networkProfile: {
            profile: 'normal',
            reelsMaxBufferLength: 16,
            reelsMaxMaxBufferLength: 24,
        },
    }), {
        prewarmingNext: true,
        shouldWarm: true,
        allowMediaLoad: true,
        startLevel: -1,
        abrEwmaDefaultEstimate: 5_000_000,
        preferredShortEdge: 360,
		startupBufferSeconds: 0.75,
		startupHdWaitMs: 500,
        nextBufferSeconds: 2,
        stallIndicatorDelayMs: 2_000,
        autoLevelCapping: -1,
        maxBufferLength: 3,
        maxMaxBufferLength: 3,
    });
});

test('the next reel is not prefetched offline or with data saver enabled', () => {
    for (const networkProfile of [
        { profile: 'offline', offline: true },
        { profile: 'very_slow', saveData: true },
    ]) {
        const policy = getReelPreloadPolicy({ isNext: true, networkProfile });
        assert.equal(policy.prewarmingNext, false);
        assert.equal(policy.shouldWarm, false);
        assert.equal(policy.autoLevelCapping, -1);
    }
});

test('only the direction-selected neighbor warms on a normal connection', () => {
    const slow = getReelPreloadPolicy({ isNext: true, activeReady: false, networkProfile: { profile: 'slow' } });
    assert.equal(slow.shouldWarm, true);
    assert.equal(slow.allowMediaLoad, false);
    assert.equal(slow.preferredShortEdge, 240);
    assert.equal(slow.nextBufferSeconds, 1);
    assert.equal(getReelPreloadPolicy({ isNext: true, networkProfile: { profile: 'slow' } }).allowMediaLoad, true);
    assert.equal(getReelPreloadPolicy({ isNext: true, networkProfile: { profile: 'normal' } }).shouldWarm, true);
    assert.equal(getReelPreloadPolicy({ distanceFromActive: 1, networkProfile: { profile: 'normal' } }).shouldWarm, false);
    assert.equal(getReelPreloadPolicy({ isNext: true, distanceFromActive: 2, networkProfile: { profile: 'normal' } }).shouldWarm, false);
});

test('the active reel is not capped to the warmup rendition', () => {
    const policy = getReelPreloadPolicy({
        active: true,
        isNext: true,
        networkProfile: { profile: 'normal', reelsMaxBufferLength: 16, reelsMaxMaxBufferLength: 24 },
    });

    assert.equal(policy.shouldWarm, true);
    assert.equal(policy.prewarmingNext, false);
    assert.equal(policy.autoLevelCapping, -1);
    assert.equal(policy.maxBufferLength, 16);
    assert.equal(policy.startLevel, -1);
    assert.equal(policy.abrEwmaDefaultEstimate, 5_000_000);
    assert.equal(policy.preferredShortEdge, 360);
});

test('startup uses measured capacity to choose the initial quality target', () => {
    const slow = getReelPreloadPolicy({ active: true, networkProfile: { profile: 'slow' } });
    const fast = getReelPreloadPolicy({ active: true, networkProfile: { profile: 'fast' } });
    const measured = getReelPreloadPolicy({ active: true, networkProfile: { profile: 'normal', downlinkMbps: 5 } });
    const coarseLowDownlink = getReelPreloadPolicy({ active: true, networkProfile: { profile: 'very_slow', downlinkMbps: 1.2 } });

    assert.equal(slow.startLevel, -1);
	assert.equal(slow.abrEwmaDefaultEstimate, 1_200_000);
	assert.equal(slow.preferredShortEdge, 240);
    assert.equal(fast.abrEwmaDefaultEstimate, 8_000_000);
	assert.equal(fast.preferredShortEdge, 360);
	assert.equal(measured.abrEwmaDefaultEstimate, 4_500_000);
    assert.equal(measured.preferredShortEdge, 480);
	assert.equal(coarseLowDownlink.abrEwmaDefaultEstimate, 1_080_000);
	assert.equal(coarseLowDownlink.preferredShortEdge, 180);
	assert.equal(getReelPreloadPolicy({ active: true, networkProfile: { profile: 'very_slow' } }).preferredShortEdge, 180);
});

test('startup fallback selects the highest rendition sustainable by measured throughput', () => {
	const levels = [
		{ width: 240, height: 426, bitrate: 500_000 },
		{ width: 360, height: 640, bitrate: 950_000 },
		{ width: 480, height: 854, bitrate: 1_700_000 },
		{ width: 720, height: 1280, bitrate: 3_400_000 },
	];

	assert.equal(getSustainableReelLevelIndex(levels, 1_500_000), 1);
	assert.equal(getSustainableReelLevelIndex(levels, 2_500_000), 2);
	assert.equal(getSustainableReelLevelIndex(levels, 5_000_000), 3);
	assert.equal(getSustainableReelLevelIndex(levels, 0), 0);
});

test('startup starts conservatively and only targets 480p when the network has a strong signal', () => {
    assert.equal(getReelPlaybackStartupPolicy({ profile: 'normal' }).preferredShortEdge, 360);
    assert.equal(getReelPlaybackStartupPolicy({ profile: 'normal', downlinkMbps: 2.4 }).preferredShortEdge, 360);
    assert.equal(getReelPlaybackStartupPolicy({ profile: 'normal', downlinkMbps: 5 }).preferredShortEdge, 480);
    assert.equal(getReelPlaybackStartupPolicy({ profile: 'fast' }).preferredShortEdge, 480);
    assert.equal(getReelPlaybackStartupPolicy({ profile: 'slow', downlinkMbps: 2, saveData: false }).preferredShortEdge, 240);
    assert.equal(getReelPlaybackStartupPolicy({ profile: 'fast', saveData: true }).preferredShortEdge, 180);
});

test('quality promotion stays below 720p and requires a sustainable higher rung', () => {
    const levels = [
        { width: 360, height: 640, bitrate: 950_000 },
        { width: 480, height: 854, bitrate: 1_700_000 },
        { width: 720, height: 1280, bitrate: 3_400_000 },
        { width: 1080, height: 1920, bitrate: 6_200_000 },
    ];

    assert.equal(getReelQualityPromotionLevelIndex(levels, 2_300_000, 0), 1);
    assert.equal(getReelQualityPromotionLevelIndex(levels, 4_600_000, 1), 2);
    assert.equal(getReelQualityPromotionLevelIndex(levels, 10_000_000, 1), 2);
    assert.equal(getReelQualityPromotionLevelIndex(levels, 1_000_000, 0), -1);
});

test('quality cap only rises after buffer and bandwidth remain stable for five seconds', () => {
    const levels = [
        { width: 360, height: 640, bitrate: 950_000 },
        { width: 480, height: 854, bitrate: 1_700_000 },
        { width: 720, height: 1280, bitrate: 3_400_000 },
    ];
    const hls = { levels, bandwidthEstimate: 2_300_000, autoLevelCapping: 0 };
    const video = { currentTime: 0, buffered: { length: 1, start: () => 0, end: () => 4 } };
    const promoter = createReelStartupQualityPromoter();
    promoter.start(0);

    assert.equal(promoter.update(hls, video, 100), false);
    assert.equal(promoter.update(hls, video, 4_900), false);
    assert.equal(hls.autoLevelCapping, 0);
    assert.equal(promoter.update(hls, video, 5_100), true);
    assert.equal(hls.autoLevelCapping, 1);
    assert.equal(promoter.update(hls, video, 10_100), false);
});

test('the initial HLS rendition selects the highest rung at or below the network target', () => {
    const levels = [
        { height: 480, bitrate: 2_000_000 },
        { height: 240, bitrate: 700_000 },
        { height: 720, bitrate: 4_000_000 },
        { height: 360, bitrate: 1_100_000 },
        { height: 1080, bitrate: 7_200_000 },
    ];

    assert.equal(getPreferredReelLevelIndex(levels, 720), 2);
    assert.equal(getPreferredReelLevelIndex(levels, 480), 0);
    assert.equal(getPreferredReelLevelIndex(levels, 180), 1);
    assert.equal(getPreferredReelLevelIndex([], 720), -1);
});

test('portrait HLS levels select the network target by short edge instead of frame height', () => {
    const levels = [
        { width: 240, height: 426, bitrate: 800_000 },
        { width: 360, height: 640, bitrate: 1_400_000 },
        { width: 480, height: 854, bitrate: 2_400_000 },
        { width: 720, height: 1280, bitrate: 4_400_000 },
        { width: 1080, height: 1920, bitrate: 7_800_000 },
    ];

    assert.equal(getPreferredReelLevelIndex(levels, 720), 3);
    assert.equal(getPreferredReelLevelIndex(levels, 1080), 4);
});

test('automatic reel quality can step down after a conservative startup estimate', () => {
    const levels = [
        { width: 240, height: 426, bitrate: 700_000, maxBitrate: 800_000 },
        { width: 360, height: 640, bitrate: 1_100_000, maxBitrate: 1_300_000 },
        { width: 480, height: 854, bitrate: 1_800_000, maxBitrate: 2_100_000 },
        { width: 720, height: 1280, bitrate: 3_400_000, maxBitrate: 3_850_000 },
        { width: 1080, height: 1920, bitrate: 6_200_000, maxBitrate: 6_900_000 },
    ];
    const hls = { levels, startLevel: -1, config: { minAutoBitrate: 0 } };

    assert.deepEqual(applyReelStartupQualityPolicy(hls, 1080), {
        preferredLevel: 4,
		requestedLevel: 4,
		minAutoBitrate: 0,
    });
    assert.equal(hls.startLevel, 4);
	assert.equal(hls.autoLevelCapping, 4);
	assert.equal(hls.config.minAutoBitrate, 0);
});

test('automatic quality leaves the bitrate floor off when a source has no HD rendition', () => {
    const levels = [
        { width: 240, height: 426, bitrate: 700_000 },
        { width: 360, height: 640, bitrate: 1_100_000 },
        { width: 480, height: 854, bitrate: 1_800_000 },
    ];
    const hls = { levels, startLevel: -1, config: { minAutoBitrate: 1_100_000 } };

    assert.deepEqual(applyReelStartupQualityPolicy(hls, 720), {
        preferredLevel: 2,
		requestedLevel: 2,
        minAutoBitrate: 0,
    });
    assert.equal(hls.startLevel, 2);
    assert.equal(hls.config.minAutoBitrate, 0);
});

test('slow startup selects a sustainable rung instead of forcing an HD timeout', () => {
	const levels = [
		{ width: 240, height: 426, bitrate: 700_000 },
		{ width: 360, height: 640, bitrate: 1_100_000 },
		{ width: 480, height: 854, bitrate: 2_000_000 },
		{ width: 720, height: 1280, bitrate: 3_600_000 },
	];
	const hls = { levels, startLevel: -1, config: { minAutoBitrate: 1_100_000 } };

	assert.deepEqual(applyReelStartupQualityPolicy(hls, 720, 1_800_000), {
		preferredLevel: 1,
		requestedLevel: 3,
		minAutoBitrate: 0,
	});
	assert.equal(hls.startLevel, 1);
});

test('promoting a reel applies buffer limits and preserves the actual HLS bandwidth estimator', () => {
    const hls = new Hls({ abrEwmaDefaultEstimate: 2_000_000 });
    try {
        hls.bandwidthEstimate = 1_400_000;
        const activePolicy = getReelPreloadPolicy({
            active: true,
            smooth: true,
            networkProfile: { profile: 'fast', downlinkMbps: 20, reelsMaxBufferLength: 16, reelsMaxMaxBufferLength: 24 },
        });
        applyReelPreloadPolicy(hls, activePolicy);

        assert.equal(hls.autoLevelCapping, -1);
        assert.equal(hls.bandwidthEstimate, 1_400_000);
        assert.equal(hls.config.maxBufferLength, 16);
        assert.equal(hls.config.maxMaxBufferLength, 24);
    } finally {
        hls.destroy();
    }
});

test('smooth playback warms only the direction-selected neighbor at 360p', () => {
    const networkProfile = { profile: 'fast', downlinkMbps: 20 };
    const neighbor = getReelPreloadPolicy({ smooth: true, isNext: true, distanceFromActive: 1, networkProfile });
    assert.equal(neighbor.shouldWarm, true);
    assert.equal(neighbor.preferredShortEdge, 360);
    assert.equal(neighbor.nextBufferSeconds, 2);
    assert.equal(getReelPreloadPolicy({ smooth: true, distanceFromActive: 1, networkProfile }).shouldWarm, false);
    assert.equal(getReelPreloadPolicy({ smooth: true, isNext: true, distanceFromActive: 2, networkProfile }).shouldWarm, false);
    assert.equal(getReelPreloadPolicy({ smooth: true, isNext: true, networkProfile: { saveData: true } }).shouldWarm, false);
});

test('smooth active playback starts conservatively on slow and unmeasured networks', () => {
    for (const [networkProfile, preferredShortEdge] of [[{}, 360], [{ profile: 'slow', downlinkMbps: 1.4 }, 240], [{ profile: 'fast', saveData: true }, 180]]) {
        const policy = getReelPreloadPolicy({ smooth: true, active: true, networkProfile });
        assert.equal(policy.preferredShortEdge, preferredShortEdge);
        assert.equal(policy.autoLevelCapping, -1);
    }
    const measured = getReelPreloadPolicy({ smooth: true, active: true, networkProfile: { profile: 'fast', downlinkMbps: 10 } });
    assert.equal(measured.preferredShortEdge, 480);
});
