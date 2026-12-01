import { createApp, h, nextTick } from 'vue';
import { createPinia, setActivePinia } from 'pinia';
import { createMemoryHistory, createRouter } from 'vue-router';
import ChatOverview from '/resources/js/spa/apps/desktop/views/messenger/children/chat/parts/ChatOverview.vue';
import ChatHeader from '/resources/js/spa/apps/desktop/views/messenger/children/chat/parts/ChatHeader.vue';
import MobileChatHeader from '/resources/js/spa/apps/mobile/views/messenger/children/chat/parts/ChatHeader.vue';
import { useChatStore } from '/resources/js/spa/apps/desktop/store/chats/chat.store.js';
import { useStoriesStore as useMobileStoriesStore } from '/resources/js/spa/apps/mobile/store/stories/stories.store.js';

window.__t = key => key;
const pinia = createPinia();
setActivePinia(pinia);
const chatStore = useChatStore();
chatStore.chatData = {
    chat_id: 'aa19c92b-7002-4214-b0ad-c024260bf187',
    type: 'direct',
    is_group: false,
    chat_info: { id: 1, name: 'Friend', avatar_url: '/avatar.png' },
};
const router = createRouter({ history: createMemoryHistory(), routes: [
    { path: '/', name: 'home', component: { render: () => h('div') } },
    { path: '/profile/:id', name: 'profile_index', component: { render: () => h('div') } },
    { path: '/messenger/group/:chat_id', name: 'messenger_group_show', component: { render: () => h('div') } },
    { path: '/messenger/c/:chat_id/info', name: 'messenger_chat_info', component: { render: () => h('div') } },
] });
await router.push('/');
await router.isReady();

const errors = [];
const app = createApp({ render: () => [h(ChatHeader), h(ChatOverview)] });
app.use(pinia);
app.use(router);
app.config.errorHandler = error => errors.push(error.message);
app.config.globalProperties.$t = key => key;
app.config.globalProperties.$config = () => '/avatar.png';
app.config.globalProperties.$embedder = () => 'Zulors';
app.config.globalProperties.$mdInline = value => value;
app.component('VerificationBadge', { render: () => null });
app.component('SvgIcon', { render: () => null });
app.mount('#app');

useMobileStoriesStore().storyRail = [{}];
const mobileApp = createApp({ render: () => h(MobileChatHeader, { chatData: {
    chat_id: 'aa19c92b-7002-4214-b0ad-c024260bf187',
    type: 'direct', is_group: false,
    chat_info: { id: 1, name: 'Friend', avatar_url: '/avatar.png' },
} }) });
mobileApp.use(pinia);
mobileApp.use(router);
mobileApp.config.errorHandler = error => errors.push(error.message);
mobileApp.config.globalProperties.$t = key => key;
mobileApp.config.globalProperties.$config = () => '/avatar.png';
mobileApp.component('SvgIcon', { render: () => null });
mobileApp.component('Name', { props: ['name'], render() { return h('span', this.name); } });
mobileApp.mount('#mobile-app');

window.messengerPreviewTest = {
    errors,
    currentRoute: () => ({ name: router.currentRoute.value.name, chat_id: router.currentRoute.value.params.chat_id }),
    async show(chatInfo) {
        chatStore.chatData = chatInfo;
        await nextTick();
        return { errors: [...errors], html: document.querySelector('#app').innerHTML };
    },
};
