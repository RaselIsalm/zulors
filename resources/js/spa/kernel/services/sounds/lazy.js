let modulePromise;
const load = () => modulePromise ||= import('./index.js').then(module => module.colibriSounds).catch(error => { modulePromise = null; throw error; });
// Avoid creating an AudioContext and parsing Howler before any sound is needed.
const colibriSounds = new Proxy({}, {
    get(_target, name) {
        if (name === 'sounds') return window.BackendEmbeds?.config?.sounds;
        if (name === 'isNotificationsSoundEnabled') return () => { try { return localStorage.getItem('notificationsSound') !== '0'; } catch { return true; } };
        return (...args) => load().then(sounds => sounds[name]?.(...args)).catch(() => {});
    }
});
export { colibriSounds };

const afterVisual = event => {
    if (event.detail?.name !== 'first_visual_ready') return;
    window.removeEventListener('zulors:startup', afterVisual);
    setTimeout(() => load().catch(() => {}), 0);
};
if (window.__zulorsStartup?.marks?.first_visual_ready) setTimeout(() => load().catch(() => {}), 0);
else window.addEventListener('zulors:startup', afterVisual);
