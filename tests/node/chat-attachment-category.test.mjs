import test from 'node:test';
import assert from 'node:assert/strict';

import {
    assertPublicationMediaType,
    publicationMediaType,
    selectPublicationMedia,
} from '../../resources/js/spa/kernel/services/media/publications/selection.js';

test('attachment type inference uses MIME and safe extension fallbacks', () => {
    assert.equal(publicationMediaType({ name: 'photo.jpg', type: 'image/jpeg' }), 'image');
    assert.equal(publicationMediaType({ name: 'clip.mov', type: 'application/octet-stream' }), 'video');
    assert.equal(publicationMediaType({ name: 'report.pdf', type: 'application/octet-stream' }), 'document');
});

test('category locks reject cross-category and GIF selections', () => {
    assert.equal(assertPublicationMediaType({ name: 'photo.webp', type: 'image/webp', size: 12 }, 'image'), 'image');
    assert.throws(() => assertPublicationMediaType({ name: 'clip.mp4', type: 'image/jpeg', size: 12 }, 'image'), /Only JPEG/);
    assert.throws(
        () => assertPublicationMediaType({ name: 'clip.mp4', type: 'video/mp4' }, 'image'),
        /Only JPEG, PNG, or WebP photos/
    );
    assert.throws(
        () => assertPublicationMediaType({ name: 'animation.gif', type: 'image/gif' }, 'image'),
        /Only JPEG, PNG, or WebP photos/
    );
});

test('native image selections retain dimensions for stable optimistic cards', async () => {
    const selection = await selectPublicationMedia({
        native_file_id: 'native-photo',
        name: 'photo.jpg',
        mime: 'image/jpeg',
        type: 'image/jpeg',
        size: 1024,
        width: 1080,
        height: 1920,
        preview_url: 'https://zulors.test/native-photo',
    }, 'account-1', { expectedType: 'image' });

    assert.deepEqual(selection.metadata.dimensions, { width: 1080, height: 1920 });
    assert.equal(selection.metadata.aspect_ratio, 0.5625);
    assert.equal(selection.metadata.orientation, 'portrait');
});

