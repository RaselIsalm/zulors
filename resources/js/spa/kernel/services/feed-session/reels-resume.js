import { readCache, writeCache } from '../cache/index.js';

const ttl = 24 * 60 * 60 * 1000;
const maxHistory = 10000;
const historyKey = viewerKey => `zulors.reels.seen.v2.${viewerKey}`;
const checkpointKey = (viewerKey, seed) => `zulors.reels.checkpoint.v2.${viewerKey}.${seed || 'default'}`;

export function canResumeReelRoute(viewerKey, routeSeed) {
    if (typeof window === 'undefined') return false;
    let entry = window.history.state?.zulorsReelCheckpoint;
    try {
        entry ||= JSON.parse(window.sessionStorage.getItem('zulors.reels.current-route') || 'null');
    } catch (error) {}
    return performance.getEntriesByType?.('navigation')[0]?.type === 'reload'
        || (entry?.viewerKey === viewerKey && entry.seed === (routeSeed || '') && entry.path === window.location.pathname);
}

export function reelIds(posts = []) {
    return [...new Set(posts.map(post => Number(typeof post === 'object' ? post?.type === 'ad' ? 0 : post?.id : post))
        .filter(id => Number.isSafeInteger(id) && id > 0))].slice(-maxHistory);
}

export function readReelHistory(viewerKey) {
    return reelIds(readCache(historyKey(viewerKey), [], ttl));
}

export function rememberReel(viewerKey, routeSeed, post, history = readReelHistory(viewerKey)) {
    if (!post || post.type === 'ad' || post.archiveKey || !post.hash_id) return history;
    const ids = reelIds([...history.filter(id => id !== Number(post.id)), post]);
    writeCache(historyKey(viewerKey), ids);
    writeCache(checkpointKey(viewerKey, routeSeed), { postId: String(post.hash_id), post });
    // History state survives a reload even in browsers that report a reload
    // of a client-side navigation as a new navigation in PerformanceTiming.
    if (typeof window !== 'undefined') {
        const entry = { viewerKey, seed: routeSeed || '', path: window.location.pathname };
        try {
            window.sessionStorage.setItem('zulors.reels.current-route', JSON.stringify(entry));
            if (window.history.state?.zulorsReelCheckpoint?.path !== entry.path
                || window.history.state?.zulorsReelCheckpoint?.viewerKey !== entry.viewerKey) {
                window.history.replaceState({ ...window.history.state, zulorsReelCheckpoint: entry }, '');
            }
        } catch (error) {
            // Local storage remains available when history writes are limited.
        }
    }
    return ids;
}

export function readReelCheckpoint(viewerKey, routeSeed) {
    const record = readCache(checkpointKey(viewerKey, routeSeed), null, ttl);
    return record?.post?.id && record.post.hash_id === record.postId ? record : null;
}

export function reelResumeFilter(ids = []) {
    const normalized = reelIds(ids);
    const serialized = normalized.join(',');
    return serialized.length <= 2048 ? serialized : normalized;
}
