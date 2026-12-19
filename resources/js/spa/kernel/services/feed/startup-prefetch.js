export function takeStartupFeedPrefetch(viewerId, signal) {
    const boot = window.__zulorsBoot;
    const prefetch = boot?.initialHomeFeed;
    if (!prefetch || prefetch.viewerId !== String(viewerId)) return null;

    boot.initialHomeFeed = null;
    signal?.addEventListener('abort', () => prefetch.controller.abort(), { once: true });
    return prefetch;
}

export async function fetchStartupFeedPage(request, { initialPrefetch, signal }) {
    if (initialPrefetch) {
        const prefetched = await initialPrefetch.response;
        if (signal?.aborted) throw new DOMException('Feed request canceled', 'AbortError');
        if (Array.isArray(prefetched?.data?.data)) return prefetched;
        if (![401, 419].includes(prefetched?.status)) {
            throw Object.assign(new Error('Could not preload the Home feed'), { response: prefetched });
        }
    }

    if (signal?.aborted) throw new DOMException('Feed request canceled', 'AbortError');
    return request.getFrom('feed');
}
