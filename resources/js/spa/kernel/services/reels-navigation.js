export const isReelsRoute = route => route?.name === 'explore_reels';

// Both primary navigation layouts enter the same feed. In particular, a
// reselect must preserve seeded URLs, playback and the current feed session.
export function createReelsNavigation(router, load) {
    let warming = null;
    let navigating = null;

    const warm = () => {
        if (isReelsRoute(router.currentRoute.value)) return Promise.resolve();
        if (warming) return warming;

        warming = Promise.resolve().then(load).catch(() => {}).finally(() => {
            warming = null;
        });
        return warming;
    };

    const navigate = event => {
        // Preserve normal link behavior for a new tab/window on desktop.
        if (event?.defaultPrevented || event?.metaKey || event?.altKey || event?.ctrlKey || event?.shiftKey
            || (event?.button !== undefined && event.button !== 0)
            || event?.currentTarget?.getAttribute?.('target') === '_blank') return;

        event?.preventDefault();
        if (isReelsRoute(router.currentRoute.value)) return;
        if (navigating) return navigating;

        warm();
        // Loading the feed is speculative; it never delays route navigation.
        navigating = router.push({ name: 'explore_reels' }).catch(() => {}).finally(() => {
            navigating = null;
        });
        return navigating;
    };

    return { warm, navigate };
}

export function leaveReels(router) {
    if (router.options.history.state.back) {
        router.back();
    } else {
        return router.push({ name: 'home_index' });
    }
}
