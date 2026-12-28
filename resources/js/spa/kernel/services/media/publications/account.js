let viewer;
let hasViewer = false;
let handler;
let scheduled = false;

export function bindPublicationAccount(callback) {
    handler = callback;
    if (hasViewer) callback(viewer);
}
export function setPublicationAccount(userId) {
    viewer = userId;
    hasViewer = true;
    // Already-running uploads are cancelled synchronously on logout/account change.
    if (handler) { handler(userId); return; }
    if (scheduled) return;
    scheduled = true;
    const start = () => import('./index.js').catch(() => { scheduled = false; });
    if (window.__zulorsStartup?.marks?.first_visual_ready || document.visibilityState === 'hidden') {
        setTimeout(start, 0);
    } else {
        const afterVisual = event => {
            if (event.detail?.name !== 'first_visual_ready') return;
            window.removeEventListener('zulors:startup', afterVisual);
            setTimeout(start, 0);
        };
        window.addEventListener('zulors:startup', afterVisual);
    }
}
