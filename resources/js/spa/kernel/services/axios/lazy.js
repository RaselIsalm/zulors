// Packaged Android only. Live browsers continue importing the original client.
let pending;
const load = () => {
    if (!pending) {
        const validation = window.__zulorsPackaged?.validation ?? Promise.resolve();
        pending = validation.then(() => import('./index.js')).catch(error => { pending = null; throw error; });
    }
    return pending;
};
const methods = ['request','get','delete','head','options','post','put','patch'];
const AxiosAuth = Object.fromEntries(methods.map(method => [method, (...args) => load().then(module => module.AxiosAuth[method](...args))]));
export { AxiosAuth };
