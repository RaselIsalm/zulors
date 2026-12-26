import { createApp, h } from 'vue';
import { createMemoryHistory, createRouter } from 'vue-router';
import { createI18n } from 'vue-i18n';
import CreatorOverview from '/resources/js/spa/kernel/vue/components/creator/CreatorOverview.vue';

const messages = JSON.parse(JSON.stringify(__CREATOR_MESSAGES__).replace(/:([a-z_]+)/g, '{$1}'));
const i18n = createI18n({ legacy: false, locale: 'en', messages: { en: messages } });
window.__t = i18n.global.t;
const router = createRouter({ history: createMemoryHistory(), routes: [
    { path: '/creator', component: { render: () => null } },
    { path: '/wallet', component: { render: () => null } },
    { path: '/publication/:hash_id', name: 'publication_index', component: { render: () => null } },
    { path: '/stories/:story_uuid', name: 'stories_index', component: { render: () => null } },
] });
await router.push('/creator');
window.creatorRouter = router;
const app = createApp({ render: () => h(CreatorOverview) });
app.use(router); app.use(i18n);
app.config.globalProperties.$getRoute = () => '/business/wallet/cashouts/new';
window.creatorUiErrors = [];
app.config.errorHandler = error => window.creatorUiErrors.push(error.message);
app.mount('#app');
