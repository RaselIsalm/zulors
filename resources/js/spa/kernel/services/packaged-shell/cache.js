export const shellCacheKey = 'zulors.android.shell.v1';
export const shellMaxAgeMs = 24 * 60 * 60 * 1000;
export const safeStartupPosts = posts => (Array.isArray(posts) ? posts : [])
    .filter(post => post?.meta?.startup_cacheable === true && !post.meta.is_sensitive && !post.meta.is_optimistic && !post.meta.is_quoting && post.type !== 'ad')
    .slice(0, 3).map(post => ({ ...post, meta: { ...post.meta, permissions: Object.fromEntries(Object.keys(post.meta.permissions || {}).map(key => [key, false])) } }));

export function readShellSnapshot(storage, now = Date.now()) {
    try {
        const entry = JSON.parse(storage.getItem(shellCacheKey) || 'null');
        const age = now - Number(entry?.timestamp || 0);
        if (entry?.schema !== 1 || !entry.viewer || String(entry.user?.id) !== String(entry.viewer)
            || !entry.policy || !entry.embeds || !Number.isFinite(age) || Number(entry.timestamp) <= 0 || age < 0 || age > shellMaxAgeMs) return null;
        const postAge = now - Number(entry.postsTimestamp ?? entry.timestamp);
        return { ...entry, posts: postAge >= 0 && postAge <= shellMaxAgeMs ? safeStartupPosts(entry.posts) : [] };
    } catch { return null; }
}

export function clearShellSnapshot() {
    try { window.localStorage.removeItem(shellCacheKey); } catch {}
}

export function saveShellSnapshot({ posts, user, policy, embeds, realtime } = {}) {
    if (typeof window === 'undefined' || !window.ZulorsStartup) return;
    const boot = window.__zulorsBoot || {};
    if (window.__zulorsPackaged && window.__zulorsPackaged.session !== 'verified') return;
    if (!boot.serverAuthenticated && !window.__zulorsPackaged) return;
    try {
        const previous = readShellSnapshot(window.localStorage);
        const viewer = String(user?.id ?? boot.authUserId ?? '');
        if (!viewer) { clearShellSnapshot(); return; }
        const same = previous?.viewer === viewer;
        const value = {
            schema: 1, viewer, user: user ?? (same ? previous.user : boot.serverAuthUser),
            policy: String(policy ?? boot.feedPolicyVersion ?? ''),
            embeds: embeds ?? window.BackendEmbeds, realtime: realtime ?? window.__zulorsRealtime,
            posts: safeStartupPosts(posts ?? (same ? previous.posts : [])),
            postsTimestamp: posts ? Date.now() : (same ? previous.postsTimestamp ?? previous.timestamp : Date.now()),
            timestamp: Date.now()
        };
        if (!value.user || String(value.user.id) !== viewer || !value.policy) return;
        window.localStorage.setItem(shellCacheKey, JSON.stringify(value));
    } catch {}
}
