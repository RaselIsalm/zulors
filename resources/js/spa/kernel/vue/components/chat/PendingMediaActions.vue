<template>
    <div class="px-1 pt-1 text-cap-l text-lab-sc" role="status">
        <span>{{ statusText }}</span>
        <span v-if="messageError" class="block text-red-900">{{ messageError }}</span>
        <div v-if="canAct" class="mt-1 flex gap-3">
            <button v-if="canRetry" type="button" :disabled="busy" class="underline" @click.stop="retry">Retry</button>
            <button type="button" :disabled="busy" class="underline" @click.stop="remove">Remove</button>
        </div>
        <span v-if="actionError" class="block text-red-900">{{ actionError }}</span>
    </div>
</template>

<script setup>
import { computed, ref } from 'vue';
import { publicationManager, publicationRows } from '@/kernel/services/media/publications/index.js';
import { colibriEventBus } from '@/kernel/events/bus/index.js';
import { messageClientUid } from '@/kernel/helpers/chat/message-identity.js';

const props = defineProps({ messageData: { type: Object, required: true } });
const emit = defineEmits(['remove']);
const busy = ref(false);
const actionError = ref('');
const uid = computed(() => messageClientUid(props.messageData));
const row = computed(() => publicationRows.value.find(item => item.client_uid === uid.value && String(item.descriptor?.chat_id) === String(props.messageData.chat_uuid)));
const stage = computed(() => row.value?.status || props.messageData.meta?.local_outgoing?.stage || 'queued');
const progress = computed(() => row.value?.progress || props.messageData.meta?.local_outgoing?.progress || 0);
const canRetry = computed(() => ['failed', 'cancelled', 'expired', 'auth_required'].includes(stage.value));
const canAct = computed(() => stage.value !== 'published' && stage.value !== 'cancelling');
const messageError = computed(() => {
    const error = row.value?.error || props.messageData.meta?.local_outgoing?.error;
    return typeof error === 'string' ? error : error?.message || '';
});
const statusText = computed(() => {
    if (stage.value === 'uploading') return `Uploading ${progress.value}%`;
    return ({ queued: 'Preparing upload', preparing: 'Preparing media', processing: 'Processing media', publishing: 'Publishing media',
        waiting: 'Waiting to resume', failed: 'Upload failed', cancelled: 'Upload cancelled', expired: 'Upload expired',
        auth_required: 'Sign in to resume', cancelling: 'Cancelling upload', published: 'Finishing message' })[stage.value] || 'Sending media';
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
