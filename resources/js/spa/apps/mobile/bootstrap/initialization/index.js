/*
|------------------------------------------------------------------
| Mobile Bootstrap Initialization
|------------------------------------------------------------------
| This file is part of the pre initialization of the VueJS application.
| It prepares the framework before the actual application starts.
|
| @Author: (Mansur Terla)
*/

import '@/kernel/helpers/helpers.js';
import 'core-js/es/array/at.js';
import 'core-js/es/string/replace-all.js';



import '@/kernel/helpers/embeds/index.js';
import '@D/core/global/global.js';

import { toastSuccess, toastError } from '@M/core/services/toasts/index.js';
import { installFriendlyAlertGuard } from '@/kernel/services/errors/index.js';


window.toastSuccess = toastSuccess;
window.toastError = toastError;
installFriendlyAlertGuard(toastError);

window.HIDE_AUTHOR_ATTRIBUTION = import.meta.env.VITE_HIDE_AUTHOR_ATTRIBUTION;

// Optional global client is prepared after first visual; API clients own their defaults.
const initializeGlobalAxios = () => import('axios').then(({ default: axios }) => {
    axios.defaults.withCredentials = true;
    axios.defaults.withXSRFToken = true;
    axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';
    window.axios = axios;
}).catch(() => {});
const afterVisual = event => {
    if (event.detail?.name !== 'first_visual_ready') return;
    window.removeEventListener('zulors:startup', afterVisual);
    setTimeout(initializeGlobalAxios, 0);
};
window.addEventListener('zulors:startup', afterVisual);

if (typeof window.syncThemeMode === 'function') window.syncThemeMode();
if (typeof window.observeSystemThemeMode === 'function') window.observeSystemThemeMode();
