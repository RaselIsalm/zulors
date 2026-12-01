<template>
    <div class="px-1 pt-1 text-cap-l text-lab-sc" role="status" :aria-label="statusText">
        <span v-if="!inlineStatus || !isActive" class="inline-flex items-center gap-1.5">
            <span v-if="isActive" class="size-1.5 animate-pulse rounded-full bg-current" aria-hidden="true"></span>
            <span v-else-if="canRetry" class="size-1.5 rounded-full bg-red-700" aria-hidden="true"></span>
            <span>{{ statusText }}</span>
        </span>
        <span v-if="messageError" class="block text-red-900">{{ messageError }}</span>
        <div v-if="canAct" class="mt-1 flex gap-3">
            <button v-if="canRetry" type="button" :disabled="busy" class="underline" @click.stop="retry">Retry</button>
            <button type="button" :disabled="busy" class="underline" @click.stop="remove">{{ actionLabel }}</button>
        </div>
        <span v-if="actionError" class="block text-red-900">{{ actionError }}</span>
    </div>
</template>

<script setup>
import { computed, ref } from 'vue';
import { publicationManager, publicationRows } from '@/kernel/services/media/publications/index.js';
import { colibriEventBus } from '@/kernel/events/bus/index.js';
import { messageClientUid } from '@/kernel/helpers/chat/message-identity.js';

const props = defineProps({ messageData: { type: Object, required: true }, inlineStatus: Boolean });
const emit = defineEmits(['remove']);
const busy = ref(false);
const actionError = ref('');
const uid = computed(() => messageClientUid(props.messageData));
const row = computed(() => publicationRows.value.find(item => item.client_uid === uid.value && String(item.descriptor?.chat_id) === String(props.messageData.chat_uuid)));
const stage = computed(() => row.value?.status || props.messageData.meta?.local_outgoing?.stage || 'queued');
const canRetry = computed(() => ['failed', 'cancelled', 'expired', 'auth_required'].includes(stage.value)
    && messageError.value !== 'Uploaded attachment does not match its declared format.');
const canAct = computed(() => stage.value !== 'published' && stage.value !== 'cancelling');
const isActive = computed(() => ['queued', 'preparing', 'uploading', 'processing', 'publishing', 'waiting'].includes(stage.value));
const actionLabel = computed(() => isActive.value ? 'Cancel' : 'Remove');
const messageError = computed(() => {
    const error = row.value?.error || props.messageData.meta?.local_outgoing?.error;
    return typeof error === 'string' ? error : error?.message || '';
});
const statusText = computed(() => {
    return ({ queued: 'Sending media', preparing: 'Preparing media', uploading: 'Sending media', processing: 'Finishing media', publishing: 'Finishing media',
        waiting: 'Waiting to resume', failed: 'Message not sent', cancelled: 'Message cancelled', expired: 'Message expired',
        auth_required: 'Sign in to resume', cancelling: 'Cancelling message', published: 'Sent' })[stage.value] || 'Sending media';
});
async function retry() {
    if (busy.value) return;
    actionError.value = '';
    if (!row.value) {
        colibriEventBus.emit('chat-media:retry-unqueued', uid.value);
        return;
    }
    busy.value = true;
    try { await publicationManager.retry(row.value); }
    catch (error) { actionError.value = error.message; }
    finally { busy.value = false; }
}
async function remove() {
    if (busy.value) return;
    actionError.value = '';
    if (!row.value) {
        colibriEventBus.emit('chat-media:remove-unqueued', uid.value);
        emit('remove', uid.value);
        return;
    }
    busy.value = true;
    try {
        await publicationManager.cancel(row.value);
        emit('remove', uid.value);
    } catch (error) { actionError.value = error.message; }
    finally { busy.value = false; }
}
</script>
