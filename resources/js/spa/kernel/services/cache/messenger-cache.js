const CACHE_NAMESPACE = 'colibri:messenger:v4:';
const pendingWrites = new Map();
let flushTimer;
const flushWrites = () => {
    clearTimeout(flushTimer);
    flushTimer = null;
    for (const [key, entry] of pendingWrites) {
        try { window.localStorage.setItem(key, JSON.stringify(entry)); } catch {}
    }
    pendingWrites.clear();
};
if (typeof window !== 'undefined') window.addEventListener?.('pagehide', flushWrites);
const DEFAULT_TTL = 1000 * 60 * 60 * 24;
const VIEWER_SCOPE_PREFIX = 'viewer-';

const canUseStorage = () => {
    try {
        return typeof window !== 'undefined' && Boolean(window.localStorage);
    }
    catch(error) {
        return false;
    }
};

const cacheKey = (scope, key) => {
    return `${CACHE_NAMESPACE}${scope}:${key}`;
};

const purgeLegacyUnscopedChatCache = () => {
    if(! canUseStorage()) {
        return;
    }

    try {
        for(let index = window.localStorage.length - 1; index >= 0; index--) {
            const key = window.localStorage.key(index);

            if(key?.startsWith(`${CACHE_NAMESPACE}chat:`)) {
                window.localStorage.removeItem(key);
            }
        }
    }
    catch(error) {}
};

purgeLegacyUnscopedChatCache();

const readMessengerCache = (scope, key, fallback = null, ttl = DEFAULT_TTL) => {
    if(! canUseStorage() || ! String(scope || '').startsWith(VIEWER_SCOPE_PREFIX)) {
        return fallback;
    }

    try {
        const entry = pendingWrites.get(cacheKey(scope, key)) || JSON.parse(window.localStorage.getItem(cacheKey(scope, key)));

        if(! entry || typeof entry !== 'object' || ! Object.prototype.hasOwnProperty.call(entry, 'data')) {
            return fallback;
        }

        if(entry.timestamp && (Date.now() - entry.timestamp) > ttl) {
            return fallback;
        }

        return entry;
    }
    catch(error) {
        return fallback;
    }
};

const writeMessengerCache = (scope, key, data) => {
    if(! canUseStorage() || ! String(scope || '').startsWith(VIEWER_SCOPE_PREFIX)) {
        return false;
    }

    try {
        pendingWrites.set(cacheKey(scope, key), { timestamp: Date.now(), data });
        if (!flushTimer) flushTimer = setTimeout(flushWrites, 150);
        flushTimer.unref?.();

        return true;
    }
    catch(error) {
        return false;
    }
};

const removeMessengerCache = (scope, key) => {
    if(! canUseStorage() || ! String(scope || '').startsWith(VIEWER_SCOPE_PREFIX)) {
        return false;
    }

    try {
        pendingWrites.delete(cacheKey(scope, key));
        window.localStorage.removeItem(cacheKey(scope, key));
        return true;
    }
    catch(error) {
        return false;
    }
};

export {
    readMessengerCache,
    writeMessengerCache,
    removeMessengerCache,
};

export default {
    read: readMessengerCache,
    write: writeMessengerCache,
    remove: removeMessengerCache,
};
