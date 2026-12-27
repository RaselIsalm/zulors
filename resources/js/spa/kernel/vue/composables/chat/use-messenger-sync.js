import BRD from '@/kernel/websockets/brd/index.js';
import { ensureRealtimeConnection } from '@/kernel/websockets/index.js';
import { onMounted, onBeforeUnmount, watch } from 'vue';

export function createMessengerSyncService(auth, chat) {
    let attached = null;
    let channel = null;
    let actor = null;
    const typers = new Map();
    const typing = event => {
        if (String(auth.userData?.id) !== actor || Number(event.data?.user?.id) === Number(actor)) return;
        if (Number(event.data?.sent_at || 0) + Number(event.data?.ttl_ms || 3500) < Date.now()) return;
        const current = chat.inboxStore.typingByChat[event.chat_uuid];
        if (!event.data?.is_typing && current?.user?.id !== event.data?.user?.id) return;
        if (!typers.has(event.chat_uuid)) typers.set(event.chat_uuid, BRD.createIncomingTypingController(state => {
            chat.inboxStore.typingByChat[event.chat_uuid] = state;
        }));
        typers.get(event.chat_uuid).receive(event);
    };

    const changed = change => {
        if (String(auth.userData?.id) !== actor) return;
        chat.applyChatChange(change);
        // WS notifications are hints; the cursor advances only through ordered sync.
        if (chat.chatId === change.chat_uuid) chat.syncChatChanges().catch(() => {});
    };
    const resume = () => {
        if (document.visibilityState === 'hidden') return;
        chat.flushPendingTextMessages().catch(() => {});
        chat.syncChatChanges().catch(() => {});
        chat.inboxStore.syncUnreadState().catch(() => {});
    };
    const attach = () => {
        const id = auth.userData?.id ? String(auth.userData.id) : null;
        if (attached === id && channel) return;
        channel?.stopListening('.chat.changed', changed);
        channel?.stopListening('.chat.typing', typing);
        attached = null; channel = null; actor = id;
        // Messenger cannot defer its connection until a background tab paints.
        // Connect before subscribing so the first message uses WS, not the 15s poll.
        if (id && !window.ColibriBRD) ensureRealtimeConnection();
        if (id && window.ColibriBRD) {
            channel = window.ColibriBRD.private(`App.Models.User.${id}`);
            channel.listen('.chat.changed', changed);
            channel.listen('.chat.typing', typing);
            attached = id;
            resume();
        }
    };
    const connected = event => {
        if (event?.detail?.connected) { attach(); resume(); }
    };
    const unwatch = watch(() => auth.userData?.id, () => { for (const typer of typers.values()) typer.stop(); typers.clear(); chat.resetForViewer(); attach(); });
    let timer;
    let started = false;

    const start = () => {
        if (started) return;
        started = true;
        attach();
        timer = setInterval(() => { attach(); resume(); }, 15000);
        window.addEventListener('online', resume);
        window.addEventListener('focus', resume);
        window.addEventListener('colibri:ws-status', connected);
        document.addEventListener('visibilitychange', resume);

        return true;
    };

    const stop = () => {
        if (started) {
            started = false;
            clearInterval(timer);
            for (const typer of typers.values()) typer.stop(); typers.clear();
            channel?.stopListening('.chat.changed', changed);
            channel?.stopListening('.chat.typing', typing);
            window.removeEventListener('online', resume);
            window.removeEventListener('focus', resume);
            window.removeEventListener('colibri:ws-status', connected);
            document.removeEventListener('visibilitychange', resume);
        }

        unwatch();
    };

    return { start, stop };
}

export function useMessengerSync(auth, chat) {
    const service = createMessengerSyncService(auth, chat);
    onMounted(service.start);
    onBeforeUnmount(service.stop);
    return service;
}
