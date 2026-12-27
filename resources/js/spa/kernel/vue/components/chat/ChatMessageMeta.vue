<template>
    <span class="chat-message-meta" :class="{ 'chat-message-meta--inline': inline }">
        <time v-if="formattedTime" :datetime="date" :title="fullDate">{{ formattedTime }}</time>
        <span v-if="receipt" role="img" :aria-label="$t('chat.status_' + receipt)"
            :title="$t('chat.status_' + receipt)" class="inline-flex size-4 shrink-0 items-center"
            :class="{ 'chat-message-meta--seen': receipt === 'seen' }">
            <SvgIcon type="line" :name="receipt === 'sent' ? 'message-check' : 'message-double-check'" />
        </span>
    </span>
</template>

<script setup>
import { computed } from 'vue';
import { formatMessageDateTime, formatMessageTime } from '@/kernel/helpers/chat/message-presentation.js';

const props = defineProps({ date: String, receipt: String, inline: Boolean });
const formattedTime = computed(() => formatMessageTime(props.date));
const fullDate = computed(() => formatMessageDateTime(props.date));
</script>

<style scoped>
.chat-message-meta {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 3px;
    min-height: 16px;
    white-space: nowrap;
    color: var(--color-lab-sc);
    font-size: 0.6875rem;
    line-height: 1.25;
    font-variant-numeric: tabular-nums;
}

.chat-message-meta--inline {
    display: inline-flex;
    float: right;
    float: inline-end;
    margin-inline-start: 8px;
}

.chat-bubble--outgoing .chat-message-meta { color: rgb(255 255 255 / 88%); }
.chat-message-meta--seen { color: var(--color-brand-900); }
.chat-bubble--outgoing .chat-message-meta--seen { color: #7dd3fc; }
</style>
