const dbName = 'zulors-reels-cards-v1';
const cardStore = 'cards';
const archiveSize = 30;
const archiveAge = 24 * 60 * 60 * 1000;
const windows = new WeakMap();
let databasePromise;

function openDatabase() {
    if (!globalThis.indexedDB) return Promise.resolve(null);
    if (!databasePromise) {
        databasePromise = new Promise((resolve, reject) => {
            const request = globalThis.indexedDB.open(dbName, 1);
            request.onupgradeneeded = () => {
                request.result.createObjectStore(cardStore).createIndex('expiresAt', 'expiresAt');
            };
            request.onsuccess = () => {
                const db = request.result;
                const expired = db.transaction(cardStore, 'readwrite').objectStore(cardStore)
                    .index('expiresAt').openCursor(IDBKeyRange.upperBound(Date.now()));
                expired.onsuccess = () => {
                    const cursor = expired.result;
                    if (!cursor) return;
                    cursor.delete();
                    cursor.continue();
                };
                resolve(db);
            };
            request.onerror = () => reject(request.error);
            request.onblocked = () => resolve(null);
        }).catch(() => null);
    }
    return databasePromise;
}

function archiveTransaction(db, mode, action) {
    return new Promise((resolve, reject) => {
        const transaction = db.transaction(cardStore, mode);
        const request = action(transaction.objectStore(cardStore));
        transaction.oncomplete = () => resolve(request.result);
        transaction.onabort = () => reject(transaction.error);
        transaction.onerror = () => reject(transaction.error);
    });
}

// Rendered cards and their neighbors stay in memory. Older cards keep a small
// identity record so indexing, deduplication and backward swipes still work.
export function maintainReelCardWindow(store, activeIndex) {
    const current = windows.get(store) || { working: false, activeIndex };
    current.activeIndex = activeIndex;
    windows.set(store, current);
    if (current.working) {
        current.queued = true;
        return;
    }
    if (store.posts.length <= 120 && !store.posts[activeIndex]?.archiveKey) return;

    current.working = true;
    current.queued = false;
    updateCardWindow(store, current).catch(() => {}).finally(() => {
        current.working = false;
        if (current.queued) maintainReelCardWindow(store, current.activeIndex);
    });
}

async function updateCardWindow(store, windowState) {
    const posts = store.posts;
    const viewer = store.viewerKey;
    const db = await openDatabase();
    if (!db || viewer !== store.viewerKey || store.posts !== posts) return;
    const center = windowState.activeIndex;
    const restoreStart = Math.max(0, center - 12);
    const restoreEnd = Math.min(posts.length, center + 13);
    const nearby = posts.slice(restoreStart, restoreEnd);
    const keys = new Set(nearby.map(post => post.archiveKey).filter(Boolean));

    for (const key of keys) {
        const batch = await archiveTransaction(db, 'readonly', entries => entries.get(key));
        if (viewer !== store.viewerKey || store.posts !== posts) return;
        const originals = new Map((batch?.posts || []).map(post => [post.id, post]));
        for (let index = restoreStart; index < restoreEnd; index++) {
            const entry = posts[index];
            if (entry?.archiveKey !== key) continue;
            const original = originals.get(entry.id);
            if (original) posts[index] = { ...original, ...entry.pendingUpdates };
        }
    }

    const distant = [];
    for (let index = 0; index < posts.length && distant.length < archiveSize; index++) {
        const post = posts[index];
        if (Math.abs(index - center) <= 60 || post.archiveKey || post.type === 'ad') continue;
        distant.push({ index, post });
    }
    if (distant.length < archiveSize) return;

    const key = `${viewer}/${store.feedSessionId}/${distant[0].post.id}/${Date.now()}`;
    await archiveTransaction(db, 'readwrite', entries => entries.put({
        expiresAt: Date.now() + archiveAge,
        posts: distant.map(({ post }) => JSON.parse(JSON.stringify(post))),
    }, key));
    if (viewer !== store.viewerKey || store.posts !== posts) return;

    for (const { index, post } of distant) {
        if (posts[index] !== post || Math.abs(index - windowState.activeIndex) <= 60) continue;
        posts[index] = {
            id: post.id, hash_id: post.hash_id, type: post.type, archiveKey: key,
            feed_session_id: post.feed_session_id,
            relations: { user: { id: post.relations?.user?.id } },
        };
    }
}
