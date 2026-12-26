import { createApp, h, ref, nextTick } from 'vue';
import VirtualChatHistory from '/resources/js/spa/kernel/vue/components/chat/VirtualChatHistory.vue';
const container = ref(null), history = ref(null);
const messages = ref(Array.from({ length: 10000 }, (_, n) => ({ id: n + 1, height: 45 + (n % 7) * 20 })));
const app = createApp({ setup: () => () => h('div', {
    ref: container, style: 'height:600px;overflow-y:auto;overflow-anchor:none',
}, [h(VirtualChatHistory, { ref: history, messages: messages.value, scrollContainer: container.value }, {
    default: ({ message }) => h('div', { style: 'height:' + message.height + 'px;box-sizing:border-box;border-bottom:1px solid #ddd' }, 'Message ' + message.id),
})]) });
app.mount('#app');
window.virtualMessengerTest = { messages, history, container, async reveal(id) { await history.value.scrollToMessage(id); await nextTick(); } };
