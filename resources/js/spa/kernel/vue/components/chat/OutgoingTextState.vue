<template>
    <div v-if="pending" class="flex flex-wrap items-center gap-2 px-1 py-1 text-xs text-lab-sc" role="status" aria-live="polite">
        <span>{{ label }}</span>
        <span v-if="pending.error" class="max-w-64 break-words">{{ pending.error }}</span>
        <button v-if="['failed', 'auth_required'].includes(pending.stage)" type="button" class="min-h-10 px-2 underline" @click="$emit('retry', pending.client_uid)">{{ $t('chat.retry_message') }}</button>
        <button v-if="['queued', 'failed', 'auth_required'].includes(pending.stage)" type="button" class="min-h-10 px-2 underline" @click="$emit('cancel', pending.client_uid)">{{ $t('chat.cancel_pending') }}</button>
    </div>
</template>
<script setup>
import { computed } from 'vue';
const props = defineProps({ pending: Object });
defineEmits(['retry', 'cancel']);
const t = key => globalThis.__t?.(key) || key;
const label = computed(() => t(`chat.outgoing_${props.pending?.stage || 'queued'}`));
</script>
