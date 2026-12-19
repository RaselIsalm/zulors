import assert from 'node:assert/strict';
import test from 'node:test';
import {
	isStoryVideoPlaybackReady,
	storyVideoHlsUrl,
	storyVideoPlaybackUrl,
} from '../../resources/js/spa/kernel/services/media/story-video-readiness.js';

test('Story playback stays unavailable until a verified optimized MP4 has a source URL', () => {
	const processingMedia = {
		source_url: 'https://cdn.example.test/raw.mov',
		playback_ready: false,
		metadata: { playback_state: 'processing', processing_mode: 'original_direct' },
	};

	assert.equal(isStoryVideoPlaybackReady(processingMedia), false);
	assert.equal(storyVideoPlaybackUrl(processingMedia), '');
	assert.equal(storyVideoHlsUrl(processingMedia), '');
});

test('Story playback exposes the canonical MP4 and its ready HLS variant', () => {
	const readyMedia = {
		source_url: 'https://cdn.example.test/optimized.mp4',
		playback_ready: true,
		metadata: {
			playback_state: 'ready',
			processing_mode: 'optimized_mp4',
			playback: {
				hls_state: 'ready',
				hls: 'https://cdn.example.test/stream.m3u8',
			},
		},
	};

	assert.equal(isStoryVideoPlaybackReady(readyMedia), true);
	assert.equal(storyVideoPlaybackUrl(readyMedia), readyMedia.source_url);
	assert.equal(storyVideoHlsUrl(readyMedia), readyMedia.metadata.playback.hls);
});

test('Story playback remains unavailable if the readiness marker has no canonical URL', () => {
	assert.equal(isStoryVideoPlaybackReady({
		playback_ready: true,
		metadata: { playback_state: 'ready', processing_mode: 'optimized_mp4' },
	}), false);
});
