export function notificationDestination(router, rawUrl, origin) {
    try {
        const url = new URL(String(rawUrl || ''), origin);
        if (!rawUrl || url.origin !== origin || url.username || url.password) return null;

        const route = router.resolve(`${url.pathname}${url.search}${url.hash}`);
        const leaf = route.matched.at(-1);
        if (!leaf || leaf.path.includes(':pathMatch(.*)')) return null;

        return {
            href: url.href,
            fullPath: route.fullPath,
            requiresAuth: route.meta.auth === true,
            redirects: Boolean(leaf.redirect),
        };
    }
    catch {
        return null;
    }
}

export async function openNotificationRoute(router, destination, canOpen, nextTick) {
    try {
        await router.isReady();
        if (destination.requiresAuth && !canOpen()) return false;

        if (router.currentRoute.value.fullPath !== destination.fullPath) {
            await router.push(destination.fullPath);
        }

        await nextTick();
        const current = router.currentRoute.value;
        return current.fullPath === destination.fullPath
            || (destination.redirects && current.redirectedFrom?.fullPath === destination.fullPath);
    }
    catch {
        return false;
    }
}

export function installNotificationNavigation(router, nextTick, onReady) {
    let generation = 0;
    const canOpen = () => window.__zulorsBoot?.isAuthenticated === true;

    const accept = (rawUrl, nativeRequestId) => {
        const destination = notificationDestination(router, rawUrl, window.location.origin);
        if (!destination) return false;

        const current = ++generation;
        const startedAt = performance.now();
        const acknowledge = (opened) => {
            if (!nativeRequestId || !window.ZulorsStartup?.notificationNavigationResult) return false;
            window.ZulorsStartup.notificationNavigationResult(nativeRequestId, opened);
            return true;
        };

        openNotificationRoute(router, destination, canOpen, nextTick).then((opened) => {
            if (current !== generation) return;

            if (opened) {
                requestAnimationFrame(() => requestAnimationFrame(() => {
                    if (current !== generation) return;
                    acknowledge(true);
                    onReady?.(performance.now() - startedAt);
                }));
            }
            else {
                const recoveryMode = window.__zulorsMobileRouteRecoveryMode;
                if (recoveryMode !== 'reload' && recoveryMode !== 'fallback' && !acknowledge(false)) {
                    window.location.assign(destination.href);
                }
            }
        });

        return true;
    };

    window.__zulorsNavigateToNotificationTarget = accept;
    if ('serviceWorker' in navigator) {
        navigator.serviceWorker.addEventListener('message', (event) => {
            if (event.data?.type !== 'zulors:navigate-notification-target') return;
            event.ports?.[0]?.postMessage({ handled: accept(event.data.url) });
        });
    }
}
