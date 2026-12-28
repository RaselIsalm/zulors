const canUseStorage = () => {
    const storage = typeof window !== 'undefined' ? window.localStorage : globalThis.localStorage;

    return Boolean(storage);
};

const now = () => {
    return Date.now();
};

function readLocalFirstSnapshot(key, fallback = null, staleAfterMs = (1000 * 60 * 5), maxAgeMs = (1000 * 60 * 60 * 24)) {
    if(! canUseStorage()) {
        return {
            data: fallback,
            timestamp: 0,
            isFresh: false,
            isStale: false,
            isExpired: false,
        };
    }

    try {
        const storage = typeof window !== 'undefined' ? window.localStorage : globalThis.localStorage;
        const cacheItem = JSON.parse(storage.getItem(key));

        if(! cacheItem || ! cacheItem.timestamp) {
            return {
                data: fallback,
                timestamp: 0,
                isFresh: false,
                isStale: false,
                isExpired: false,
            };
        }

        const observedAge = now() - Number(cacheItem.timestamp);

        if(observedAge > maxAgeMs) {
            const storage = typeof window !== 'undefined' ? window.localStorage : globalThis.localStorage;
            storage.removeItem(key);

            return {
                data: fallback,
                timestamp: Number(cacheItem.timestamp),
                isFresh: false,
                isStale: false,
                isExpired: true,
            };
        }

        return {
            data: cacheItem.data ?? fallback,
            timestamp: Number(cacheItem.timestamp),
            isFresh: observedAge <= staleAfterMs,
            isStale: observedAge > staleAfterMs,
            isExpired: false,
        };
    }
    catch (error) {
        return {
            data: fallback,
            timestamp: 0,
            isFresh: false,
            isStale: false,
            isExpired: false,
        };
    }
}

function writeLocalFirstSnapshot(key, data, timestamp = now()) {
    if(! canUseStorage()) {
        return;
    }

    try {
        const storage = typeof window !== 'undefined' ? window.localStorage : globalThis.localStorage;
        storage.setItem(key, JSON.stringify({
            data: data,
            timestamp: timestamp
        }));
    }
    catch (error) {
        // Browser storage can be unavailable or full. Cache is only a speed-up.
    }
}

function mergeLocalFeed(previousPosts = [], nextPosts = [], limit = 30) {
    const merged = [];
    const seen = new Set();
    const candidates = [];

    if(Array.isArray(previousPosts)) {
        candidates.push(...previousPosts);
    }

    if(Array.isArray(nextPosts)) {
        candidates.push(...nextPosts);
    }

    for(const post of candidates) {
        if(! post || typeof post !== 'object') {
            continue;
        }

        const uniqueKey = post.id ?? post.hash_id ?? post.meta?.client_id ?? null;

        if(uniqueKey === null || seen.has(String(uniqueKey))) {
            continue;
        }

        seen.add(String(uniqueKey));
        merged.push(post);

        if(merged.length >= limit) {
            break;
        }
    }

    return merged;
}

function readCache(key, fallback = null, ttl = (1000 * 60 * 60)) {
    if(! canUseStorage()) {
        return fallback;
    }

    try {
        const storage = typeof window !== 'undefined' ? window.localStorage : globalThis.localStorage;
        const cacheItem = JSON.parse(storage.getItem(key));

        if(! cacheItem || ! cacheItem.timestamp) {
            return fallback;
        }

        if((now() - cacheItem.timestamp) > ttl) {
            storage.removeItem(key);

            return fallback;
        }

        return cacheItem.data ?? fallback;
    }
    catch (error) {
        return fallback;
    }
}

function readCacheEntry(key, ttl = (1000 * 60 * 60)) {
    if(! canUseStorage()) {
        return null;
    }

    try {
        const storage = typeof window !== 'undefined' ? window.localStorage : globalThis.localStorage;
        const cacheItem = JSON.parse(storage.getItem(key));

        if(! cacheItem || ! cacheItem.timestamp) {
            return null;
        }

        if((now() - cacheItem.timestamp) > ttl) {
            storage.removeItem(key);

            return null;
        }

        return cacheItem;
    }
    catch (error) {
        return null;
    }
}

function writeCache(key, data) {
    writeLocalFirstSnapshot(key, data);
}

function evictViewerAppCaches(viewerId) {
    if(! viewerId || ! canUseStorage()) {
        return 0;
    }

    const storage = typeof window !== 'undefined' ? window.localStorage : globalThis.localStorage;
    const userId = String(viewerId);
    const variantPrefixes = ['mobile', 'desktop'].flatMap((variant) => [
        `colibri.${variant}.recommend.follow.v1.${userId}`,
        `colibri.${variant}.stories.feed.v2.${userId}`,
        `colibri.${variant}.stories.rail.v1.${userId}`,
        `colibri.${variant}.stories.rail.v2.${userId}`,
        `colibri.${variant}.explore.people.first_page.v2.${userId}.`,
        `colibri.${variant}.explore.posts.first_page.v2.${userId}.`,
        `colibri.${variant}.explore.reels.first_page.v1.${userId}.`,
    ]);
    const viewerPrefixes = [
        `zulors.profile.header.v1.viewer-${userId}.`,
        `colibri:messenger:v2:viewer-${userId}:`,
        `colibri:messenger:v3:viewer-${userId}:`,
        `colibri:messenger:v4:viewer-${userId}:`,
        `colibri:mobile:messenger-inbox:v2:viewer-${userId}:`,
        `colibri:desktop:messenger-inbox:v2:viewer-${userId}:`,
    ];
    const globalBootstrapKeys = new Set([
        'colibri.mobile.bootstrap.v1',
        'colibri.desktop.bootstrap.v1',
    ]);
    let removed = 0;

    try {
        for(let index = storage.length - 1; index >= 0; index--) {
            const key = storage.key(index);

            if(! key) {
                continue;
            }

            const isViewerCache = viewerPrefixes.some(prefix => key.startsWith(prefix)) || variantPrefixes.some((prefix) => {
                return key.startsWith(prefix) && (prefix.endsWith('.') || key.length === prefix.length || key[prefix.length] === '.');
            });

            if(globalBootstrapKeys.has(key) || isViewerCache) {
                storage.removeItem(key);
                removed++;
            }
        }
    }
    catch (error) {
        // Local storage can be unavailable; cache cleanup must not block auth.
    }

    return removed;
}

export {
    readCache,
    readCacheEntry,
    readLocalFirstSnapshot,
    writeCache,
    writeLocalFirstSnapshot,
    evictViewerAppCaches,
    mergeLocalFeed,
};
