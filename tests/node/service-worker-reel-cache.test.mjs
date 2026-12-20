import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import vm from 'node:vm';

const workerSource = await readFile(new URL('../../public/pwa/service-worker.js', import.meta.url), 'utf8');

function createWorkerHarness() {
    const origin = 'https://app.example.test';
    const listeners = new Map();
    const responses = new Map();
    const requests = [];
    const stored = new Map();

    class WorkerRequest extends Request {
        constructor(input, init) {
            super(input instanceof Request ? input : new URL(input, origin).href, init);
        }
    }

    const cache = {
        async match(request) {
            const response = stored.get(request instanceof Request ? request.url : new URL(request, origin).href);
            return response?.clone() || undefined;
        },
        async put(request, response) {
            const key = request instanceof Request ? request.url : new URL(request, origin).href;
            stored.set(key, response.clone());
        },
        async delete(request) {
            const key = request instanceof Request ? request.url : new URL(request, origin).href;
            return stored.delete(key);
        },
    };
    const caches = {
        async open() { return cache; },
        async keys() { return ['zulors-media-v2']; },
        async delete() { return true; },
    };
    const self = {
        location: { href: `${origin}/pwa/service-worker.js?v=test`, origin },
        addEventListener(type, listener) { listeners.set(type, listener); },
        skipWaiting() {},
        clients: { claim: async () => {} },
    };
    const fetch = async (request) => {
        requests.push(request);
        if (request.headers?.has('range')) {
            return new Response('range bytes', { status: 206, headers: { 'content-length': '11' } });
        }
        const url = request instanceof Request ? request.url : new URL(request, origin).href;
        const responseFactory = responses.get(url);
        const response = responseFactory ? responseFactory() : new Response('x', { headers: { 'content-length': '1' } });
        if (!response.headers.has('cache-control')) response.headers.set('cache-control', 'public, max-age=60');
        return response;
    };

    vm.runInNewContext(workerSource, { self, caches, fetch, Request: WorkerRequest, Response, URL, setTimeout, clearTimeout });

    async function dispatchFetch(request) {
        let responsePromise;
        listeners.get('fetch')({ request, respondWith(value) { responsePromise = value; } });
        const response = await responsePromise;
        await new Promise((resolve) => setImmediate(resolve));
        return response;
    }

    async function updateWindow(current = [], next = [], prefetch = true, preferredShortEdge = 720, currentBufferSeconds = 5, nextBufferSeconds = 2) {
        let completion = Promise.resolve();
        listeners.get('message')({
            data: {
                type: 'ZULORS_REELS_CACHE_WINDOW',
                current,
                next,
                trustedMediaOrigins: ['https://media.zulors.com'],
                prefetch,
                preferredShortEdge,
                currentBufferSeconds,
                nextBufferSeconds,
            },
            waitUntil(value) { completion = value; },
        });
        await completion;
    }

    async function mediaMeta() {
        const response = await cache.match(new WorkerRequest('/__zulors_media_cache_meta__'));
        return response ? response.json() : { entries: {} };
    }

    return { origin, cache, requests, responses, updateWindow, dispatchFetch, mediaMeta, Request: WorkerRequest };
}

test('offline navigation uses the neutral shell and never stores personalized HTML', async () => {
    const worker = createWorkerHarness();
    const url = `${worker.origin}/messenger/inbox`;
    const request = new worker.Request(url);
    Object.defineProperty(request, 'mode', { value: 'navigate' });
    worker.responses.set(url, () => new Response('Personalized inbox', { headers: { 'Cache-Control': 'private, no-store' } }));
    await worker.cache.put('/pwa/offline.html', new Response('Offline shell'));
    assert.equal(await (await worker.dispatchFetch(request)).text(), 'Personalized inbox');
    assert.equal(await worker.cache.match(request), undefined);

    worker.responses.set(url, () => { throw new TypeError('offline'); });
    assert.equal(await (await worker.dispatchFetch(request)).text(), 'Offline shell');

    const auth = new worker.Request('/auth/login');
    Object.defineProperty(auth, 'mode', { value: 'navigate' });
    assert.equal(await worker.dispatchFetch(auth), undefined);
});

test('authenticated media marked private is not written to the shared worker cache', async () => {
    const worker = createWorkerHarness();
    const request = new worker.Request('/media/private.jpg');
    worker.responses.set(request.url, () => new Response('private', { headers: { 'Cache-Control': 'private, no-store' } }));

    assert.equal(await (await worker.dispatchFetch(request)).text(), 'private');
    assert.equal(await worker.cache.match(request), undefined);
});

test('Android native media previews bypass the service worker for playback and seeking', async () => {
    const worker = createWorkerHarness();
    const path = '/__zulors_native_media__/12345678-1234-1234-1234-123456789abc';

    for (const destination of ['image', 'video', 'audio', '']) {
        const request = new worker.Request(path, destination === 'video' ? { headers: { Range: 'bytes=0-' } } : undefined);
        Object.defineProperty(request, 'destination', { value: destination });
        assert.equal(await worker.dispatchFetch(request), undefined);
    }

    assert.equal(worker.requests.length, 0);
    assert.equal(await worker.cache.match(path), undefined);
});

test('the current reel keeps its poster ahead of older low-priority media at the LRU entry limit', async () => {
    const worker = createWorkerHarness();
    const currentUrl = `${worker.origin}/media/current.jpg`;
    await worker.updateWindow([currentUrl], []);
    await worker.dispatchFetch(new worker.Request(currentUrl));

    for (let index = 0; index < 160; index++) {
        await worker.dispatchFetch(new worker.Request(`${worker.origin}/media/older-${index}.jpg`));
    }

    const meta = await worker.mediaMeta();
    assert.equal(Object.keys(meta.entries).length, 160);
    assert.equal(meta.entries[currentUrl]?.priority, 3);
    assert.equal(meta.entries[`${worker.origin}/media/older-0.jpg`], undefined);
    assert.ok(meta.entries[currentUrl]);
});

test('a Range request bypasses cached full media and keeps its partial response semantics', async () => {
    const worker = createWorkerHarness();
    const url = `${worker.origin}/media/video.mp4`;
    await worker.dispatchFetch(new worker.Request(url));

    const partial = await worker.dispatchFetch(new worker.Request(url, { headers: { Range: 'bytes=0-10' } }));

    assert.equal(partial.status, 206);
    assert.equal(await partial.text(), 'range bytes');
    const full = await worker.cache.match(new worker.Request(url));
    assert.equal(full.status, 200);
});

test('a prioritized HLS master passes priority to its variant playlist and first segment', async () => {
    const worker = createWorkerHarness();
    const masterUrl = `${worker.origin}/media/master.m3u8`;
    const variantUrl = `${worker.origin}/media/360/index.m3u8`;
    const segmentUrl = `${worker.origin}/media/360/segment_00000.ts`;
    worker.responses.set(masterUrl, () => new Response('#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=900000,RESOLUTION=640x360\n360/index.m3u8\n', {
        headers: { 'content-type': 'application/vnd.apple.mpegurl' },
    }));
    worker.responses.set(variantUrl, () => new Response('#EXTM3U\n#EXTINF:4.0,\nsegment_00000.ts\n#EXT-X-ENDLIST\n', {
        headers: { 'content-type': 'application/vnd.apple.mpegurl' },
    }));
    await worker.updateWindow([masterUrl], []);
    await worker.dispatchFetch(new worker.Request(masterUrl));
    await worker.dispatchFetch(new worker.Request(variantUrl));
    await worker.dispatchFetch(new worker.Request(segmentUrl));

    const meta = await worker.mediaMeta();
    assert.equal(meta.entries[masterUrl]?.priority, 3);
    assert.equal(meta.entries[variantUrl]?.priority, 3);
    assert.equal(meta.entries[segmentUrl]?.priority, 3);
});

test('a playback cache window fetches the current and next HLS manifest, variant, and first segment', async () => {
    const worker = createWorkerHarness();
    const playback = [
        {
            master: `${worker.origin}/current/master.m3u8`,
            variant: `${worker.origin}/current/360/index.m3u8`,
            segment: `${worker.origin}/current/360/segment.ts`,
        },
        {
            master: `${worker.origin}/next/master.m3u8`,
            variant: `${worker.origin}/next/360/index.m3u8`,
            segment: `${worker.origin}/next/360/segment.ts`,
        },
        {
            master: `${worker.origin}/next-two/master.m3u8`,
            variant: `${worker.origin}/next-two/360/index.m3u8`,
            segment: `${worker.origin}/next-two/360/segment.ts`,
        },
    ];

    playback.forEach(({ master, variant }) => {
        worker.responses.set(master, () => new Response('#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=900000,RESOLUTION=640x360\n360/index.m3u8\n', {
            headers: { 'content-type': 'application/vnd.apple.mpegurl' },
        }));
        worker.responses.set(variant, () => new Response('#EXTM3U\n#EXTINF:4.0,\nsegment.ts\n#EXT-X-ENDLIST\n', {
            headers: { 'content-type': 'application/vnd.apple.mpegurl' },
        }));
    });

    await worker.updateWindow([playback[0].master], [playback[1].master, playback[2].master]);

    const requestedUrls = worker.requests.map((request) => request.url);
    const meta = await worker.mediaMeta();

    for (const [index, item] of playback.entries()) {
        for (const url of [item.master, item.variant, item.segment]) {
            assert.ok(requestedUrls.includes(url), `expected prefetch request for ${url}`);
        }
        const expectedPriority = index === 0 ? 3 : 2;
        assert.equal(meta.entries[item.master]?.priority, expectedPriority);
        assert.equal(meta.entries[item.variant]?.priority, expectedPriority);
        assert.equal(meta.entries[item.segment]?.priority, expectedPriority);
    }
});

test('a cache window can update priorities without network prefetch', async () => {
    const worker = createWorkerHarness();
    const masterUrl = `${worker.origin}/media/master.m3u8`;

    await worker.updateWindow([masterUrl], [], false);

    assert.deepEqual(worker.requests, []);
});

test('the current and next HLS windows prefetch their network-appropriate starting rung', async () => {
    const worker = createWorkerHarness();
    const current = {
        master: 'https://media.zulors.com/current/master.m3u8',
        low: 'https://media.zulors.com/current/360/index.m3u8',
        hd: 'https://media.zulors.com/current/720/index.m3u8',
        lowSegment: 'https://media.zulors.com/current/360/segment.ts',
        hdSegment: 'https://media.zulors.com/current/720/segment.ts',
    };
    const next = {
        master: 'https://media.zulors.com/next/master.m3u8',
        low: 'https://media.zulors.com/next/360/index.m3u8',
        hd: 'https://media.zulors.com/next/720/index.m3u8',
        lowSegment: 'https://media.zulors.com/next/360/segment.ts',
        hdSegment: 'https://media.zulors.com/next/720/segment.ts',
    };
    const master = () => new Response([
        '#EXTM3U',
        '#EXT-X-STREAM-INF:BANDWIDTH=1400000,RESOLUTION=360x640',
        '360/index.m3u8',
        '#EXT-X-STREAM-INF:BANDWIDTH=4400000,RESOLUTION=720x1280',
        '720/index.m3u8',
        '',
    ].join('\n'), { headers: { 'content-type': 'application/vnd.apple.mpegurl' } });
    const variant = () => new Response('#EXTM3U\n#EXTINF:4.0,\nsegment.ts\n#EXT-X-ENDLIST\n', {
        headers: { 'content-type': 'application/vnd.apple.mpegurl' },
    });
    for (const item of [current, next]) {
        worker.responses.set(item.master, () => master(item));
        worker.responses.set(item.low, variant);
        worker.responses.set(item.hd, variant);
        worker.responses.set(item.lowSegment, () => new Response('low segment'));
        if (item.hdSegment) worker.responses.set(item.hdSegment, () => new Response('HD segment'));
    }

    await worker.updateWindow([current.master], [next.master], true, 720);

    const requestedUrls = worker.requests.map((request) => request.url);
    assert.ok(requestedUrls.includes(current.master));
    assert.ok(requestedUrls.includes(current.hd));
    assert.ok(requestedUrls.includes(current.hdSegment));
    assert.ok(!requestedUrls.includes(current.low));
    assert.ok(requestedUrls.includes(next.hd));
    assert.ok(requestedUrls.includes(next.hdSegment));
    assert.ok(!requestedUrls.includes(next.low));
    assert.ok(await worker.cache.match(new worker.Request(current.hdSegment)));
});

test('the active reel prefetches enough segments for five seconds while each upcoming reel gets two seconds', async () => {
    const worker = createWorkerHarness();
    const currentMaster = 'https://media.zulors.com/current/master.m3u8';
    const currentVariant = 'https://media.zulors.com/current/720/index.m3u8';
    const nextMaster = 'https://media.zulors.com/next/master.m3u8';
    const nextVariant = 'https://media.zulors.com/next/720/index.m3u8';
    const playlist = (base, segmentCount) => [
        '#EXTM3U',
        ...Array.from({ length: segmentCount }, (_, index) => [`#EXTINF:2.0,`, `segment_${index}.ts`]).flat(),
        '#EXT-X-ENDLIST',
        '',
    ].join('\n');
    const master = (variantUrl) => new Response('#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=4400000,RESOLUTION=720x1280\n720/index.m3u8\n', {
        headers: { 'content-type': 'application/vnd.apple.mpegurl' },
    });

    worker.responses.set(currentMaster, () => master(currentVariant));
    worker.responses.set(nextMaster, () => master(nextVariant));
    worker.responses.set(currentVariant, () => new Response(playlist(currentVariant, 4), {
        headers: { 'content-type': 'application/vnd.apple.mpegurl' },
    }));
    worker.responses.set(nextVariant, () => new Response(playlist(nextVariant, 4), {
        headers: { 'content-type': 'application/vnd.apple.mpegurl' },
    }));

    await worker.updateWindow([currentMaster], [nextMaster]);

    const requested = new Set(worker.requests.map((request) => request.url));
    for(let index = 0; index < 3; index++) {
        assert.ok(requested.has(`https://media.zulors.com/current/720/segment_${index}.ts`));
    }
    assert.ok(!requested.has('https://media.zulors.com/current/720/segment_3.ts'));
    assert.ok(requested.has('https://media.zulors.com/next/720/segment_0.ts'));
    assert.ok(!requested.has('https://media.zulors.com/next/720/segment_1.ts'));
});

test('the service worker rejects unrelated cross-origin media cache URLs', async () => {
    const worker = createWorkerHarness();
    const untrustedMaster = 'https://media.example.test/video/master.m3u8';

    await worker.updateWindow([untrustedMaster], []);

    assert.deepEqual(worker.requests, []);
    assert.equal(await worker.cache.match(new worker.Request(untrustedMaster)), undefined);
});

test('immutable cached media is served without a duplicate network request', async () => {
    const worker = createWorkerHarness();
    const url = 'https://media.zulors.com/video/segment.ts';
    worker.responses.set(url, () => new Response('immutable segment', {
        headers: { 'content-length': '17', 'cache-control': 'public, max-age=31536000, immutable' },
    }));

    const first = await worker.dispatchFetch(new worker.Request(url));
    const second = await worker.dispatchFetch(new worker.Request(url));

    assert.equal(await first.text(), 'immutable segment');
    assert.equal(await second.text(), 'immutable segment');
    assert.equal(worker.requests.length, 1);
});
