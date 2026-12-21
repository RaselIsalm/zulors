const STORAGE_KEY = 'zulors.app.lifecycle.v1';
const MAX_AGE_MS = 1000 * 60 * 60 * 24;
const COLD_ENTRY_CONTEXTS = new Set(['cold_home', 'notification', 'oauth']);
const TASK_RESTORE_CONTEXTS = new Set(['task_restore', 'renderer_restore']);

const canUseStorage = () => typeof window !== 'undefined' && Boolean(window.localStorage);

const readState = () => {
    if(! canUseStorage()) return null;

    try {
        const value = JSON.parse(window.localStorage.getItem(STORAGE_KEY));
        if(! value || (Date.now() - Number(value.savedAt || 0)) > MAX_AGE_MS) return null;
        return value;
    }
    catch(error) {
        return null;
    }
};

const writeState = (state) => {
    if(! canUseStorage()) return;
    try {
        window.localStorage.setItem(STORAGE_KEY, JSON.stringify({
            ...state,
            savedAt: Date.now(),
        }));
    }
    catch(error) {
        // Lifecycle state is an optimization and must never block navigation.
    }
};

const captureState = (router) => ({
    path: router?.currentRoute?.value?.fullPath || window.location.pathname + window.location.search,
    scrollX: Number(window.scrollX || 0),
    scrollY: Number(window.scrollY || 0),
});

function installAppLifecycleState(router, variant = 'web') {
    if(typeof window === 'undefined' || typeof document === 'undefined') return () => {};

    let launchContext = 'browser';
    let nativeBridgeAvailable = false;
    try {
        const bridge = window.ZulorsStartup;
        nativeBridgeAvailable = typeof bridge?.launchContext === 'function';
        if(nativeBridgeAvailable) launchContext = String(bridge.launchContext() || 'cold_home');
    }
    catch(error) {
        launchContext = 'cold_home';
        nativeBridgeAvailable = true;
    }

    const coldNativeEntry = nativeBridgeAvailable && COLD_ENTRY_CONTEXTS.has(launchContext);
    const taskRestoreEntry = nativeBridgeAvailable && TASK_RESTORE_CONTEXTS.has(launchContext);
    let nativeSavedState = null;
    if(taskRestoreEntry) {
        try {
            const rawState = window.ZulorsStartup.savedLifecycleState?.();
            const savedState = rawState ? JSON.parse(rawState) : null;
            if(savedState?.route) {
                const savedUrl = new URL(savedState.route, window.location.origin);
                nativeSavedState = {
                    path: savedUrl.pathname + savedUrl.search + savedUrl.hash,
                    scrollX: Number(savedState.scrollX || 0),
                    scrollY: Number(savedState.scrollY || 0),
                    variant,
                    savedAt: Date.now(),
                };
            }
        }
        catch(error) {
            // Native saved state is an optimization; local storage remains a fallback.
        }
    }
    let disposed = false;
    let initialVisualReady = !nativeBridgeAvailable;
    let initialTaskRestorePending = taskRestoreEntry;
    const handleVisibilityChange = () => document.hidden ? save() : restore();
    const handleAppPause = () => save();
    const save = () => {
        if(disposed || initialTaskRestorePending) return;

        const state = { ...captureState(router), variant };
        writeState(state);
        try {
            window.ZulorsStartup?.rememberLifecycleState?.(state.path, state.scrollX, state.scrollY);
        }
        catch(error) {
            // Native task snapshots are optional and must never block navigation.
        }
    };
    const restore = (preferNativeState = false) => {
        if(disposed || !initialVisualReady) return;
        const currentPath = router?.currentRoute?.value?.fullPath || window.location.pathname + window.location.search;
        const state = preferNativeState && nativeSavedState?.path === currentPath
            ? nativeSavedState
            : readState();
        if(! state || state.path !== currentPath) return;

        window.requestAnimationFrame?.(() => {
            window.scrollTo({ left: state.scrollX || 0, top: state.scrollY || 0, behavior: 'auto' });
            window.dispatchEvent(new CustomEvent('zulors:app-state-restore', { detail: state }));
        });
        if(preferNativeState) nativeSavedState = null;
    };

    const rememberNativeRoute = (route) => {
        const bridge = window.ZulorsStartup;
        if(typeof bridge?.rememberSafeRoute !== 'function' || !route || !String(route).startsWith('/')) return;

        try {
            bridge.rememberSafeRoute(String(route));
        }
        catch(error) {
            // Native route persistence is a startup optimization only.
        }
    };

    const handleStartup = (event) => {
        if(event?.detail?.name !== 'first_visual_ready') return;

        initialVisualReady = true;
        if(taskRestoreEntry) {
            initialTaskRestorePending = false;
            restore(true);
        }
        else if(!coldNativeEntry) {
            restore();
        }
    };

    window.addEventListener('pagehide', save);
    document.addEventListener('visibilitychange', handleVisibilityChange);
    window.addEventListener('pageshow', restore);
    window.addEventListener('zulors:app-resume', restore);
    window.addEventListener('zulors:app-pause', handleAppPause);
    window.addEventListener('zulors:startup', handleStartup);
    router?.afterEach?.((to, from, failure) => {
        if (failure) return;
        document.documentElement?.classList.toggle('zulors-reels-route', to?.name === 'explore_reels');
        rememberNativeRoute(to?.fullPath || router.currentRoute?.value?.fullPath);
        window.requestIdleCallback?.(save) || window.setTimeout(save, 0);
    });

    return () => {
        disposed = true;
        window.removeEventListener('pagehide', save);
        window.removeEventListener('pageshow', restore);
        window.removeEventListener('zulors:app-resume', restore);
        window.removeEventListener('zulors:app-pause', handleAppPause);
        window.removeEventListener('zulors:startup', handleStartup);
        document.removeEventListener('visibilitychange', handleVisibilityChange);
    };
}

export { installAppLifecycleState, readState, writeState };
