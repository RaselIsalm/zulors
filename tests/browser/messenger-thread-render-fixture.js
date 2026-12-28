import { createApp, h, ref, nextTick } from 'vue';
import { createPinia, setActivePinia } from 'pinia';
import { createMemoryHistory, createRouter } from 'vue-router';
const platform = new URLSearchParams(location.search).get('platform') || 'desktop';
const MessengerChat = (await import(/* @vite-ignore */ '/resources/js/spa/apps/' + platform + '/views/messenger/children/chat/MessengerChat.vue')).default;
const { useAuthStore } = await import(/* @vite-ignore */ '/resources/js/spa/apps/' + platform + '/store/auth/auth.store.js');
const { useChatStore } = await import(/* @vite-ignore */ '/resources/js/spa/apps/' + platform + '/store/chats/chat.store.js');
const { useInboxStore } = await import(/* @vite-ignore */ '/resources/js/spa/apps/' + platform + '/store/chats/inbox.store.js');

window.__t = key => key;
const pinia = createPinia();
setActivePinia(pinia);
const authStore = useAuthStore();
authStore.user = { id: 7, name: 'Sender', avatar_url: '/avatar.png' };
const chatStore = useChatStore();
const chatId = '54fbb698-68b9-46bc-9699-cef127ebef28';
chatStore.chatId = chatId;
chatStore.chatDataChatId = chatId;
chatStore.chatMessagesChatId = chatId;
chatStore.chatMessagesLoaded = true;
chatStore.chatData = {
    chat_id: chatId, type: 'direct', is_group: false, meta: { is_participant: true },
    chat_info: { id: 8, name: 'Friend', username: 'friend', avatar_url: '/avatar.png' },
};
chatStore.chatMessages = [
    { id: 1, user_id: 7, date: { iso: '2026-12-01T13:00:00Z', generic: '2026-12-01' } },
    { id: 2, user_id: 7, date: { iso: '2026-12-01T13:01:00Z', generic: '2026-12-01' } },
];
chatStore.prepareChatForRoute = () => true;
chatStore.fetchChatData = async () => chatStore.chatData;
chatStore.fetchChatMessages = async () => chatStore.chatMessages;
chatStore.markMessagesAsRead = () => true;
useInboxStore().findChatById = () => null;

const router = createRouter({ history: createMemoryHistory(), routes: [
    { path: '/messenger/c/:chat_id', name: 'messenger_chat', component: MessengerChat },
] });
await router.push(`/messenger/c/${chatId}`);
await router.isReady();

const stub = { render: () => h('div') };
const renderedMessage = { props: ['messageData'], render() { return h('div', { class: 'test-message' }, this.messageData.id); } };
const renderableChat = {
    ...MessengerChat,
    components: {
        ...MessengerChat.components,
        ChatHeader: stub,
        ChatOverview: stub,
        ChatMessage: renderedMessage,
        ChatDateSeparator: stub,
        ChatForm: stub,
        ChatEditor: stub,
        Soundbar: stub,
        ChatFormLock: stub,
        ForwardMessageDialog: stub,
    },
};
const errors = [];
const app = createApp(renderableChat);
app.use(pinia);
app.use(router);
app.config.errorHandler = error => errors.push(error.message);
app.config.globalProperties.$t = key => key;
app.component('SvgIcon', stub); app.component('Border', stub); app.directive('outside-click', {});
const vm = app.mount('#app');
window.messengerThreadTest = { errors, store: chatStore, vm, helpers: { createApp, h, ref, nextTick } };
