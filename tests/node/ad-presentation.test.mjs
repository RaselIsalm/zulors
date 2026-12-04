import test from 'node:test';
import assert from 'node:assert/strict';
import { reelsCropStyle } from '../../resources/js/spa/kernel/services/media/ad-presentation.js';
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
