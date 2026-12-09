import test from 'node:test';
import assert from 'node:assert/strict';
import { campaignFeedImageStyle, campaignFeedVideoStyle, reelsCropStyle } from '../../resources/js/spa/kernel/services/media/ad-presentation.js';
import { fitMediaPreviewSize } from '../../resources/js/spa/kernel/services/media/media-preview-sizing.js';

test('legacy ads never get an implicit crop', () => {
    assert.deepEqual(reelsCropStyle(null), {});
    assert.deepEqual(reelsCropStyle({ reels: { approved: false, x: 20, y: 80 } }), {});
});
test('approved crop preserves the same frame across viewport ratios', () => {
    const style = reelsCropStyle({ reels: { approved: true, x: 20, y: 80 } });
    assert.equal(style.objectFit, 'cover');
    assert.equal(style.objectPosition, '20% 80%');
    assert.equal(style.width, 'min(100cqw, 56.25cqh)');
});
test('preview scales both dimensions without upscaling', () => {
    assert.deepEqual(fitMediaPreviewSize(1080, 1920, 800, 400), { width: 225, height: 400 });
    assert.deepEqual(fitMediaPreviewSize(120, 80, 800, 400), { width: 120, height: 80 });
});

test('campaign Feed limits tall images and videos to 4:5 and preserves wider ratios', () => {
    for (const [width, height, ratio] of [[180, 320, 4 / 5], [800, 1000, 4 / 5], [320, 320, 1], [320, 180, 16 / 9], [420, 180, 21 / 9]]) {
        const dimensions = { width, height };
        const style = { aspectRatio: String(ratio) };
        assert.deepEqual(campaignFeedImageStyle({ metadata: { dimensions } }), style);
        assert.deepEqual(campaignFeedVideoStyle({ dimensions }), style);
    }
});

test('campaign Feed resolves video dimensions when campaign or poster metadata is missing', () => {
    const poster = { width: 180, height: 320 };
    const decoded = { width: 320, height: 180 };
    const metadata = { display_dimensions: decoded, dimensions: poster };
    assert.deepEqual(campaignFeedVideoStyle(null), { aspectRatio: '1' });
    assert.deepEqual(campaignFeedVideoStyle(null, null, poster), { aspectRatio: '0.8' });
    assert.deepEqual(campaignFeedVideoStyle(metadata, null, poster), { aspectRatio: String(16 / 9) });
    assert.deepEqual(campaignFeedVideoStyle(metadata, poster, decoded), { aspectRatio: '0.8' });
});
