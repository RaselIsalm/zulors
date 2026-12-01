import { ref, onBeforeUnmount, watch } from 'vue';
import { publicationManager, publicationRows } from '@/kernel/services/media/publications/index.js';
import { colibriEventBus } from '@/kernel/events/bus/index.js';
import { messageClientUid } from '@/kernel/helpers/chat/message-identity.js';
import { assertPublicationMediaType, isPublicationMedia, publicationMediaType, selectPublicationMedia, releasePublicationSelection } from '@/kernel/services/media/publications/selection.js';

export function useMediaPublication(kind) {
    const selections = ref([]);
    const selecting = ref(false);
    let mounted = true;
    let picking = false;
    let sequence = 0;
    let clientUid = crypto.randomUUID();
    const clear = (preservePreviewUrl = null) => {
        sequence++;
        clientUid = crypto.randomUUID();
        selections.value.forEach(item => {
            if (item.preview_url !== preservePreviewUrl) releasePublicationSelection(item);
        });
        selections.value = [];
    };
    const select = async (file, options = {}) => {
        if (selecting.value) return false;
        const selectionSequence = sequence;
        selecting.value = true;
        try {
            if (!file) return false;
            const expectedType = options?.expectedType || null;
            if (expectedType) assertPublicationMediaType(file, expectedType);
            else if (!isPublicationMedia(file)) return false;
            if (!await publicationManager.enabled(kind)) return false;
            if (!mounted || selectionSequence !== sequence) return false;
            if (kind !== 'post' && selections.value.length) clear();
            if (selections.value.length >= 10 || (selections.value.length && (selections.value[0].type !== 'image' || publicationMediaType(file) !== 'image'))) throw new Error('Choose one media file, or up to 10 photos.');
            const token = sequence;
            const account = publicationManager.account;
            const item = await selectPublicationMedia(file, account, { expectedType, chatMedia: kind === 'chat' });
            if (!mounted || token !== sequence) { releasePublicationSelection(item); return true; }
            if (kind === 'chat') item.capture_poster?.();
            selections.value.push(item);
            return true;
        } finally { selecting.value = false; }
    };
    const pick = async (type, input) => {
        if (picking || selecting.value) return;
        if (!publicationManager.bridge.connect?.() || (type === 'document' && !publicationManager.nativeCapability?.document_picker)) {
            input?.click();
            return;
        }
        picking = true;
        try {
            const items = await publicationManager.pick(kind, type);
            if (items === null) input?.click();
            else for (const item of items) {
                if (!await select(item, { expectedType: type === 'media' ? null : type })) throw new Error('Choose a supported file for this attachment category.');
            }
        } finally { picking = false; }
    };
    const remove = item => {
        releasePublicationSelection(item);
        selections.value = selections.value.filter(value => value.client_uid !== item.client_uid);
    };
    const enqueue = descriptor => publicationManager.enqueue({ ...descriptor, kind, client_uid: clientUid }, selections.value);
    const getClientUid = () => clientUid;
    const newClientUid = () => { clientUid = crypto.randomUUID(); return clientUid; };
    onBeforeUnmount(() => { mounted = false; clear(); });
    return { selections, selecting, select, pick, remove, clear, enqueue, newClientUid, getClientUid };
}

export function useChatMediaPublication(chatStore, content, reply, state) {
    const composer = useMediaPublication('chat');
    const cancelledBeforeEnqueue = new Set();
    const refreshingPublished = new Set();
    watch(() => chatStore.chatId, () => composer.clear());
    watch([publicationRows, () => chatStore.chatId], ([rows]) => {
        for (const oldRow of rows) {
            if (!oldRow.superseded_by || oldRow.descriptor?.kind !== 'chat' || String(oldRow.descriptor.chat_id) !== String(chatStore.chatId)) continue;
            const nextRow = rows.find(candidate => candidate.key === oldRow.superseded_by);
            if (nextRow) chatStore.rekeyOptimisticMedia(oldRow.client_uid, nextRow.client_uid);
        }
        for (const row of rows) {
            if (row.descriptor?.kind !== 'chat' || String(row.descriptor.chat_id) !== String(chatStore.chatId)) continue;
            const uid = row.client_uid || row.descriptor.client_uid;
            if (cancelledBeforeEnqueue.has(uid)) continue;
            if (!uid || row.status === 'published' || row.discard_requested) {
                if (row.status === 'published' && chatStore.chatMessages.some(message => messageClientUid(message) === uid && String(message.id).startsWith('local-'))) {
                    if (!refreshingPublished.has(uid)) {
                        refreshingPublished.add(uid);
                        chatStore.fetchChatMessages({ force: true, preferCache: false }).catch(() => {}).finally(() => refreshingPublished.delete(uid));
                    }
                }
                if (row.discard_requested && !row.superseded_by) chatStore.removeOptimisticMediaByUid(uid);
                continue;
            }
            const item = row.descriptor.items?.[0];
            if (!item) continue;
            chatStore.appendOptimisticMediaMessage({
                selection: item,
                content: row.descriptor.content || '',
                parentId: row.descriptor.parent_id || null,
                clientUid: uid,
            });
            chatStore.setOptimisticMediaState(uid, { stage: row.status, progress: row.progress || 0, error: row.error || null });
        }
    }, { immediate: true });
    const submit = async () => {
        if (!composer.selections.value.length) return false;
        if (state.isSubmitting || composer.selecting.value) return true;
        const chatId = chatStore.chatId;
        state.isSubmitting = true;
        const publicationClientUid = composer.getClientUid();
        const selection = composer.selections.value[0];
        const submittedContent = content.value;
        const submittedReply = reply.value;
        chatStore.appendOptimisticMediaMessage({
            selection,
            content: submittedContent,
            parentMessage: submittedReply,
            parentId: submittedReply?.id || null,
            clientUid: publicationClientUid,
        });
        selection.poster_promise?.then(poster => {
            if (!poster || chatStore.chatId !== chatId) return;
            const pending = chatStore.chatMessages.find(message =>
                messageClientUid(message) === publicationClientUid && message.meta?.local_outgoing?.pending
            );
            if (pending?.relations?.media) pending.relations.media.thumbnail_url = poster;
        });
        try {
            const row = await composer.enqueue({ chat_id: chatId, content: submittedContent, ...(submittedReply ? { parent_id: submittedReply.id } : {}) });
            if (cancelledBeforeEnqueue.delete(publicationClientUid)) {
                await publicationManager.cancel(row);
                return true;
            }
            if (composer.getClientUid() === publicationClientUid) composer.clear(selection.file ? null : selection.preview_url);
            if (chatStore.chatId === chatId) { content.value = ''; reply.value = null; }
        } catch (error) {
            cancelledBeforeEnqueue.delete(publicationClientUid);
            chatStore.setOptimisticMediaState(publicationClientUid, { stage: 'failed', error: error.message });
            globalThis.toastError?.(error.message);
        }
        finally { state.isSubmitting = false; }
        return true;
    };
    const retryUnqueued = uid => {
        if (uid === composer.getClientUid() && !state.isSubmitting) submit();
    };
    const removeUnqueued = uid => {
        if (uid !== composer.getClientUid()) return;
        if (state.isSubmitting) cancelledBeforeEnqueue.add(uid);
        composer.clear();
        chatStore.removeOptimisticMediaByUid(uid);
    };
    colibriEventBus.on('chat-media:retry-unqueued', retryUnqueued);
    colibriEventBus.on('chat-media:remove-unqueued', removeUnqueued);
    onBeforeUnmount(() => {
        colibriEventBus.off('chat-media:retry-unqueued', retryUnqueued);
        colibriEventBus.off('chat-media:remove-unqueued', removeUnqueued);
    });
    return { ...composer, submit };
}
