import { clearShellSnapshot, readShellSnapshot, saveShellSnapshot } from './cache.js';

export function liveShellFallback(reason) {
    if (window.__zulorsPackaged?.fallback) return;
    if (window.__zulorsPackaged) window.__zulorsPackaged.fallback = true;
    try { window.ZulorsStartup?.packagedShellFallback?.(String(reason)); } catch {}
}

export function requestShellConfiguration() {
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 10000);
    return fetch('/api/bootstrap/app-shell', {
        credentials: 'include', cache: 'no-store',
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        signal: controller.signal
    }).then(async response => {
        const body = await response.json().catch(() => null);
        if (response.status === 409 && body?.redirect) {
            const target = new URL(body.redirect, location.origin);
            if (target.origin === location.origin) location.replace(target.href);
        }
        if (!response.ok || body?.data?.schema !== 1 || typeof body.data.enabled !== 'boolean'
            || !body.data.embeds?.routes?.user_auth_index || !body.data.embeds?.config
            || typeof body.data.auth?.status !== 'boolean') throw Object.assign(new Error('Shell configuration unavailable'), { status: response.status });
        return body.data;
    }).finally(() => clearTimeout(timeout));
}

export function preparePackagedStartup(defaults) {
    let snapshot = null;
    let storageAvailable = true;
    try { snapshot = readShellSnapshot(window.localStorage); } catch { storageAvailable = false; }
    const state = window.__zulorsPackaged = { session: 'pending', viewer: snapshot?.viewer ?? null, fallback: false };
    if (!storageAvailable) { liveShellFallback('storage_unavailable'); return null; }
    window.BackendEmbeds = snapshot?.embeds ?? defaults.embeds;
    window.__zulorsRealtime = snapshot?.realtime ?? { reverb: { enabled: false } };
    // A remembered viewer is display state, never server-authenticated state.
    window.__zulorsBoot = {
        variant: 'mobile', packaged: true, authUserId: snapshot?.viewer ?? null,
        isAuthenticated: Boolean(snapshot), feedPolicyVersion: snapshot?.policy ?? 'unknown',
        cachedBootstrap: snapshot ? { auth: { status: true, user: snapshot.user }, home_feed: { posts: snapshot.posts } } : null,
        bootstrapCache: snapshot,
    };
    if (snapshot) {
        window.__zulorsBoot.packagedUser = snapshot.user;
        window.__zulorsBoot.packagedFeed = { posts: snapshot.posts };
    }
    const invalidateViewer = () => {
        clearShellSnapshot();
        window.__zulorsBoot.packagedUser = null;
        window.__zulorsBoot.packagedFeed = null;
        window.__zulorsBoot.cachedBootstrap = null;
        window.dispatchEvent(new CustomEvent('zulors:shell-rejected'));
        window.dispatchEvent(new CustomEvent('zulors:account-scope-changed', { detail: { viewerId: null } }));
    };
    const validate = () => {
        state.session = 'pending';
        state.validation = requestShellConfiguration().then(data => {
        window.ZulorsStartup?.setPackagedShellEnabled?.(data.enabled);
        if (!data.enabled) { state.session = 'rejected'; liveShellFallback('disabled'); throw new Error('Packaged shell disabled'); }
        const user = data.auth?.user ?? null;
        const matches = (!state.viewer || String(user?.id) === state.viewer)
            && (!snapshot || String(data.feed_policy_version) === snapshot.policy);
        state.session = matches && user ? 'verified' : 'rejected';
        if (!matches || !user) invalidateViewer();
        state.configuration = data;
        window.__zulorsRealtime = data.realtime;
        window.BackendEmbeds = data.embeds;
        window.syncThemeMode?.();
        Object.assign(window.__zulorsBoot, {
            serverAuthenticated: Boolean(user), serverAuthUserId: user?.id ?? null, serverAuthUser: user,
            feedPolicyVersion: String(data.feed_policy_version),
        });
        if (!matches) {
            // Discard the remembered tree before displaying another account.
            liveShellFallback('viewer_changed');
            throw new Error('Viewer changed');
        }
        state.session = user ? 'verified' : 'guest';
        if (!user) {
            const login = new URL(data.embeds.routes.user_auth_index, location.origin);
            if (login.origin === location.origin) location.replace(login.href);
        }
        saveShellSnapshot({ user, policy: data.feed_policy_version, embeds: data.embeds, realtime: data.realtime });
        window.dispatchEvent(new CustomEvent('zulors:shell-validated', { detail: data }));
        return data;
    }).catch(error => {
        if (state.session === 'pending') state.session = 'unavailable';
        if ([401, 403].includes(error.status)) { clearShellSnapshot(); state.session = 'rejected'; invalidateViewer(); liveShellFallback('session_rejected'); }
        else if (error.status === 404 || error.status === 409) liveShellFallback('server_incompatible');
        else if (!snapshot) liveShellFallback('no_cached_home');
        throw error;
    });
        state.validation.catch(() => {});
        return state.validation;
    };
    validate();
    const retry = () => {
        if (state.session === 'unavailable' && !state.fallback) validate();
    };
    window.addEventListener('online', retry);
    window.addEventListener('focus', retry);
    // Existing theme helpers see the remembered theme before Vue executes.
    const theme = window.BackendEmbeds.theme || 'light';
    document.documentElement.dataset.theme = theme;
    document.body.dataset.theme = theme;
    const themeCss = window.__zulorsPackagedTheme?.[theme];
    if (themeCss) document.getElementById('shell-theme').href = themeCss;
    return snapshot;
}

export function installLiveShellRefresh() {
    if (!window.ZulorsStartup || window.__zulorsPackaged) return;
    const listener = event => {
        if (event.detail?.name !== 'first_visual_ready') return;
        window.removeEventListener('zulors:startup', listener);
        setTimeout(() => requestShellConfiguration().then(data => {
            window.ZulorsStartup?.setPackagedShellEnabled?.(data.enabled);
            if (!data.auth?.user) { clearShellSnapshot(); return; }
            saveShellSnapshot({ user: data.auth.user, policy: data.feed_policy_version, embeds: data.embeds, realtime: data.realtime });
        }).catch(() => {}), 500);
    };
    window.addEventListener('zulors:startup', listener);
}
