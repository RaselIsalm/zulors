import { ref, onBeforeUnmount, watch } from 'vue';
import { publicationManager, publicationRows } from '@/kernel/services/media/publications/index.js';
import { colibriEventBus } from '@/kernel/events/bus/index.js';
import { messageClientUid } from '@/kernel/helpers/chat/message-identity.js';
import { inferAudioExtension } from '@/kernel/helpers/media/audio/index.js';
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
            if (kind === 'chat' && (/image\/(gif|hei[cf])/.test(file.type || '') || /\.(gif|heic|heif)$/i.test(file.name || ''))) throw new Error(globalThis.__t?.('chat.unsupported_photo_format') || 'Choose JPEG, PNG or WebP. GIF and HEIC/HEIF are not supported.');
            const expectedType = options?.expectedType || null;
            if (expectedType) assertPublicationMediaType(file, expectedType);
            else if (!isPublicationMedia(file)) return false;
            if (!await publicationManager.enabled(kind)) return false;
            if (!mounted || selectionSequence !== sequence) return false;
            if (!['post', 'chat'].includes(kind) && selections.value.length) clear();
            if (selections.value.length >= 10 || (kind !== 'chat' && selections.value.length && (selections.value[0].type !== 'image' || publicationMediaType(file) !== 'image'))) throw new Error(kind === 'chat' ? 'Choose up to 10 attachments.' : 'Choose one media file, or up to 10 photos.');
            const type = publicationMediaType(file);
            const limit = publicationManager.capability?.chat_limits?.max_bytes?.[type];
            if (kind === 'chat' && limit && file.size > limit) throw new Error('This file exceeds the ' + Math.round(limit / 1048576) + ' MB limit.');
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
    const voiceTarget = () => ({ chatId: chatStore.chatId, viewer: chatStore.cacheViewerId,
        account: publicationManager.account, reply: reply.value });
    const voiceTargetIsCurrent = target => target.chatId === chatStore.chatId
        && target.viewer === chatStore.cacheViewerId && target.account === publicationManager.account;

    const submitVoice = async (target, recording, isActive) => {
        const assertTarget = () => {
            if (!isActive() || !target.chatId || !target.account || !voiceTargetIsCurrent(target)) {
                throw new Error(globalThis.__t('chat.voice_conversation_changed'));
            }
        };
        assertTarget();
        if (state.isSubmitting || composer.selecting.value) throw new Error(globalThis.__t('chat.preparing_attachments'));
        state.isSubmitting = true;
        let selection;
        try {
            const enabled = await publicationManager.enabled('chat');
            assertTarget();
            const mime = (recording.mimeType || recording.blob.type || 'audio/webm').replace(/^video\/webm/, 'audio/webm');
            const extension = inferAudioExtension(mime, 'webm');
            const file = new File([recording.blob], `voice-note-${recording.clientUid}.${extension}`, { type: mime });
            file.duration_seconds = recording.duration;
            assertPublicationMediaType(file, 'audio');
            const limit = publicationManager.capability?.chat_limits?.max_bytes?.audio;
            if (!enabled || (limit && file.size > limit)) throw new Error(globalThis.__t('chat.attachment_unavailable'));
            selection = await selectPublicationMedia(file, target.account, { expectedType: 'audio', chatMedia: true });
            assertTarget();
            selection.client_uid = recording.clientUid;
            await publicationManager.enqueue({
                kind: 'chat', chat_id: target.chatId, expected_actor_id: Number(target.account),
                client_uid: recording.clientUid, ...(target.reply ? { parent_id: target.reply.id } : {}),
            }, [selection], { beforePersist: assertTarget });
            if (isActive() && voiceTargetIsCurrent(target) && reply.value?.id === target.reply?.id) reply.value = null;
        } finally {
            if (selection) releasePublicationSelection(selection);
            state.isSubmitting = false;
        }
    };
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
        if (!composer.selections.value.length || state.isSubmitting || composer.selecting.value) return false;
        const chatId = chatStore.chatId;
        const actor = publicationManager.account;
        const selected = [...composer.selections.value];
        const submittedContent = content.value;
        const submittedReply = reply.value;
        if (Array.from(submittedContent).length > 2200) throw new Error('Captions can contain up to 2200 characters.');
        selected.forEach((selection, index) => {
            selection.chat_send ||= { kind: 'chat', chat_id: chatId, expected_actor_id: Number(actor), client_uid: selection.client_uid,
                content: index === 0 ? submittedContent : '', ...(submittedReply ? { parent_id: submittedReply.id } : {}) };
        });
        state.isSubmitting = true;
        try {
            for (const [index, selection] of selected.entries()) {
                if (publicationManager.account !== actor) throw new Error('Your account changed. Open the conversation again.');
                const uid = selection.client_uid;
                if (chatStore.chatId === chatId) chatStore.appendOptimisticMediaMessage({ selection,
                    content: index === 0 ? submittedContent : '', parentMessage: submittedReply,
                    parentId: submittedReply?.id || null, clientUid: uid });
                try {
                    await publicationManager.enqueue(selection.chat_send, [selection]);
                    // Preview ownership transfers to the optimistic row until acknowledgement.
                    composer.selections.value = composer.selections.value.filter(item => item.client_uid !== uid);
                    if (index === 0 && chatStore.chatId === chatId && publicationManager.account === actor && content.value === submittedContent && reply.value?.id === submittedReply?.id) {
                        content.value = ''; reply.value = null;
                    }
                } catch (error) {
                    if (chatStore.chatId === chatId) chatStore.setOptimisticMediaState(uid, { stage: 'failed', error: error.message });
                    throw error;
                }
            }
            if (chatStore.chatId === chatId && publicationManager.account === actor && content.value === submittedContent && reply.value?.id === submittedReply?.id) {
                content.value = ''; reply.value = null;
            }
            return true;
        } catch (error) {
            globalThis.toastError?.(error.message);
            return false;
        } finally { state.isSubmitting = false; }
    };
    const retryUnqueued = uid => {
        if (composer.selections.value.some(item => item.client_uid === uid) && !state.isSubmitting) submit();
    };
    const removeUnqueued = uid => {
        if (!composer.selections.value.some(item => item.client_uid === uid)) return;
        if (state.isSubmitting) cancelledBeforeEnqueue.add(uid);
        const selection = composer.selections.value.find(item => item.client_uid === uid);
        if (selection) composer.remove(selection);
        chatStore.removeOptimisticMediaByUid(uid);
    };
    colibriEventBus.on('chat-media:retry-unqueued', retryUnqueued);
    colibriEventBus.on('chat-media:remove-unqueued', removeUnqueued);
    onBeforeUnmount(() => {
        colibriEventBus.off('chat-media:retry-unqueued', retryUnqueued);
        colibriEventBus.off('chat-media:remove-unqueued', removeUnqueued);
    });
    return { ...composer, submit, submitVoice, voiceTarget };
}
