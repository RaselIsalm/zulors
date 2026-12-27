import '@/kernel/helpers/embeds/index.js';
import { preparePackagedStartup, liveShellFallback } from '@/kernel/services/packaged-shell/runtime.js';

try {
    history.replaceState(history.state, '', '/');
    preparePackagedStartup(window.__zulorsPackagedDefaults);
    if (!window.__zulorsPackaged.fallback) import('./application.js').catch(error => { console.error('Packaged application failed', error); liveShellFallback('module_load'); });
} catch { liveShellFallback('initialization'); }
