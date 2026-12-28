import test from 'node:test';
import assert from 'node:assert/strict';
import { marketplaceImages } from '../../resources/js/business/marketplace-images.js';

const tick = () => new Promise(resolve => setImmediate(resolve));
const file = name => new File(['image'], name, { type: 'image/png' });

function fixture() {
    let counter = 0;
    const requests = [];
    const transfers = [];
    const released = [];
    const gallery = marketplaceImages('/images', {
        uuid: () => `photo-${++counter}`,
        preview: f => `blob:${f.name}`,
        release: url => released.push(url),
        send: async (url, method) => {
            requests.push({ url, method });
            return method === 'POST' ? { token: 'editor', items: [] } : {};
        },
        prepare: async f => ({ file: f }),
        transfer: (url, f, position, signal, progress) => new Promise((resolve, reject) => {
            transfers.push({ url, f, position, signal, progress, resolve, reject });
            signal.addEventListener('abort', () => reject(new Error('cancelled')), { once: true });
        }),
    });
    return { gallery, requests, transfers, released };
}

const ready = transfer => transfer.resolve({ state: 'ready', url: null });

test('three independent uploads start while further selections remain visible and queue', async () => {
    const { gallery, transfers } = fixture();
    await gallery.init();
    gallery.chooseFiles([file('one.png'), file('two.png'), file('three.png'), file('four.png')]);
    gallery.chooseFiles([file('five.png')]);
    assert.equal(gallery.items.length, 5);
    assert.equal(gallery.items.every(item => item.preview), true);
    await tick();
    assert.equal(transfers.length, 3);
    ready(transfers[1]); await tick();
    assert.equal(transfers.length, 4);
    ready(transfers[0]); await tick();
    assert.equal(transfers.length, 5);
    for (const transfer of transfers.slice(2)) ready(transfer);
    await tick();
    assert.equal(gallery.items.every(item => item.state === 'ready'), true);
    gallery.destroy();
});

test('remove hides immediately, aborts the transfer, and persists the tombstone', async () => {
    const { gallery, requests, transfers, released } = fixture();
    await gallery.init();
    gallery.chooseFiles([file('one.png'), file('two.png')]); await tick();
    const removing = gallery.remove(gallery.items[0]);
    assert.equal(gallery.items.length, 1);
    assert.equal(transfers[0].signal.aborted, true);
    await removing;
    assert.equal(requests.at(-1).method, 'DELETE');
    assert.deepEqual(released, ['blob:one.png']);
    ready(transfers[1]); await tick();
    assert.equal(gallery.items.length, 1);
    gallery.destroy();
});

test('save waits for the same queued transfers and retry reuses the image identity', async () => {
    const { gallery, transfers } = fixture();
    const saved = [];
    await gallery.init();
    gallery.chooseFiles([file('one.png'), file('two.png')]); await tick();
    gallery.save({ submitForm: async (...args) => saved.push(args) });
    assert.equal(saved.length, 0);
    transfers[1].reject(new Error('network')); ready(transfers[0]); await tick();
    assert.equal(gallery.items[1].state, 'failed');
    assert.equal(saved.length, 0);
    gallery.retry(gallery.items[1]); await tick();
    assert.equal(transfers[2].url, transfers[1].url);
    gallery.save({ submitForm: async (...args) => saved.push(args) });
    ready(transfers[2]); await tick();
    assert.deepEqual(saved, [['editor', ['photo-1', 'photo-2']]]);
    gallery.destroy();
});

test('a fifty-photo selection drains without losing entries or exceeding three active transfers', async () => {
    const { gallery, transfers } = fixture();
    await gallery.init();
    gallery.chooseFiles(Array.from({ length: 50 }, (_, index) => file(`photo-${index}.png`)));
    assert.equal(gallery.items.length, 50);
    await tick();
    for (let index = 0; index < 50; index++) {
        assert.ok(transfers.length - index <= 3);
        ready(transfers[index]);
        await tick();
    }
    assert.equal(gallery.items.filter(item => item.state === 'ready').length, 50);
    gallery.destroy();
});
