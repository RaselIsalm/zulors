let connectionModule;
let pending;

// Preserve the synchronous return once loaded; callers also rebind on ws-status.
const ensureRealtimeConnection = () => {
    if (connectionModule) return connectionModule.ensureRealtimeConnection();
    if (!pending) {
        const validation = window.__zulorsPackaged?.validation ?? Promise.resolve();
        pending = validation.then(() => {
            if (window.__zulorsPackaged && window.__zulorsPackaged.session !== 'verified') return null;
            return import('./index.js').then(module => {
                connectionModule = module;
                return module.ensureRealtimeConnection();
            });
        }).catch(() => { pending = null; });
    }
    return window.ColibriBRD ?? null;
};

export { ensureRealtimeConnection };
export default ensureRealtimeConnection;
