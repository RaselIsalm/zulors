import { watch, onBeforeUnmount, nextTick } from 'vue';
import { messengerDatabase } from '../../../services/chat/messenger-db.js';
import { resizeChatComposer } from '../chat-composer/index.js';

export function useConversationDraft(store, text, reply, field) {
    let scope;
    let epoch = 0;
    let timer;
    let loading = false;
    let edit = 0;
    let reported = false;
    const snapshot = () => ({ content: text.value, reply: reply.value ? JSON.parse(JSON.stringify(reply.value)) : null });
    const save = (target, value) => {
        if (!target?.actor || !target?.chat) return;
        return messengerDatabase.draft(target.actor, target.chat, value).catch(error => {
            if (!reported) { reported = true; globalThis.toastError?.(error.message); }
        });
    };
    watch([() => store.cacheViewerId, () => store.chatId], async ([actor, chat]) => {
        const previous = scope;
        const previousValue = snapshot();
        clearTimeout(timer);
        if (previous) save(previous, previousValue);
        const token = ++epoch;
        scope = { actor, chat };
        loading = true;
        text.value = ''; reply.value = null;
        await nextTick();
        const startEdit = edit;
        try {
            const draft = actor && chat ? await messengerDatabase.draft(actor, chat) : null;
            if (token === epoch && edit === startEdit && !text.value && !reply.value) {
                text.value = draft?.content || ''; reply.value = draft?.reply || null;
                await nextTick(); resizeChatComposer(field.value);
            }
        } catch (error) { if (!reported) { reported = true; globalThis.toastError?.(error.message); } }
        finally { if (token === epoch) { loading = false; save(scope, snapshot()); } }
    }, { immediate: true, flush: 'sync' });
    watch([text, reply], () => {
        edit++;
        if (loading) return;
        clearTimeout(timer);
        const target = { ...scope };
        const value = snapshot();
        timer = setTimeout(() => save(target, value), 250);
    }, { flush: 'sync', deep: false });
    onBeforeUnmount(() => { clearTimeout(timer); save(scope, snapshot()); epoch++; });
    return {
        async submit() {
            const target = { ...scope };
            const original = snapshot();
            const content = original.content.trim();
            if (!content) return false;
            await store.sendMessage({ chat_id: target.chat, content, parent_id: original.reply?.id || null, parent_message: original.reply });
            if (target.actor === scope?.actor && target.chat === scope?.chat && text.value === original.content && reply.value?.id === original.reply?.id) {
                text.value = ''; reply.value = null;
                clearTimeout(timer);
                await save(target, snapshot());
                await nextTick(); resizeChatComposer(field.value);
            }
            return true;
        },
    };
}
