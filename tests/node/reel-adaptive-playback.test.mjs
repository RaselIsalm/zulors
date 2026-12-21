import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';

import {
    buildAdaptiveVideoSource,
    getDirectPlaybackFallback,
} from '../../resources/js/spa/kernel/services/media/adaptive-video/index.js';

test('an allowlisted HLS master is preferred while the canonical MP4 remains the fallback', () => {
    const media = {
        source_url: 'https://cdn.example.test/original.mp4',
        extension: 'mp4',
        metadata: {
            playback: {
                hls: 'https://cdn.example.test/master.m3u8',
                hls_state: 'ready',
            },
        },
    };

    assert.deepEqual(buildAdaptiveVideoSource(media), {
        url: 'https://cdn.example.test/master.m3u8',
        type: 'application/vnd.apple.mpegurl',
        transport: 'hls',
    });
    assert.deepEqual(getDirectPlaybackFallback(media), {
        url: 'https://cdn.example.test/original.mp4',
        type: 'video/mp4',
        transport: 'direct',
    });
});

test('missing or failed HLS metadata resolves directly to the original MP4', () => {
    const media = {
        source_url: 'https://cdn.example.test/original.mp4',
        extension: 'mp4',
        metadata: {
            playback: {
                hls: null,
                hls_state: 'failed',
            },
        },
    };

    assert.equal(buildAdaptiveVideoSource(media).url, media.source_url);
    assert.equal(buildAdaptiveVideoSource(media).transport, 'direct');
    assert.equal(getDirectPlaybackFallback(media).url, media.source_url);
});

test('Reels prepare the HLS manifest independently of starting or stopping segment loads', async () => {
    for (const app of ['mobile', 'desktop']) {
        const source = await readFile(new URL(
            `../../resources/js/spa/apps/${app}/components/reels/ReelVideoPlayer.vue`,
            import.meta.url,
        ), 'utf8');
        const mediaAttachedBlock = source.split('instance.on(Hls.Events.MEDIA_ATTACHED,')[1]?.split('instance.attachMedia')[0] || '';
        const manifestParsedBlock = source.split('instance.on(Hls.Events.MANIFEST_PARSED,')[1]?.split('instance.on(')[0] || '';
        const playbackWindow = source.split('const syncPlaybackWindow =')[1]?.split('const suspendPlaybackForLifecycle')[0] || '';

        assert.match(mediaAttachedBlock, /instance\.loadSource\(source\.url\)/);
        assert.doesNotMatch(mediaAttachedBlock, /startLoad|stopLoad/);
        assert.match(manifestParsedBlock, /hlsManifestReady = true;[\s\S]*syncPlaybackWindow\(\)/);
        assert.match(playbackWindow, /if\(hlsInstance && hlsManifestReady\)[\s\S]*startHlsLoad\(\)[\s\S]*stopLoad\(\)/);
    }
});
