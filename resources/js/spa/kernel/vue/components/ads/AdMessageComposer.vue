<template>
    <form class="space-y-2 border-t border-bord-pr bg-fill-pr p-3" @submit.prevent="send">
        <div class="flex items-start justify-between gap-2">
            <AdMessageCard :card="entry.card" />
            <button type="button" class="min-h-11 shrink-0 rounded-lg px-2 text-sm font-medium text-lab-sc" :disabled="sending" @click="dismiss">
                {{ $t('chat.ad_messenger.remove_card') }}
            </button>
        </div>
        <div class="flex flex-wrap items-end gap-2">
            <textarea v-model="draft" :disabled="sending" :maxlength="maxLength" rows="1"
                class="min-h-11 min-w-0 flex-1 resize-y rounded-xl border border-bord-pr bg-fill-pr px-3 py-2 text-base text-lab-pr"
                :aria-label="$t('chat.ad_messenger.question')" :placeholder="$t('chat.ad_messenger.question')" @input="persistDraft"></textarea>
            <button type="submit" class="min-h-11 shrink-0 rounded-xl bg-brand-900 px-4 text-sm font-semibold text-white disabled:opacity-60" :disabled="sending">
                {{ $t(sending ? 'chat.ad_messenger.sending' : error ? 'chat.ad_messenger.retry' : 'chat.ad_messenger.send') }}
            </button>
        </div>
        <p v-if="error" role="alert" class="text-sm text-red-600">{{ error }}</p>
    </form>
</template>

<script setup>
import { ref } from 'vue';
import AdMessageCard from './AdMessageCard.vue';
import { useI18n } from 'vue-i18n';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
import { createChatClientUid } from '@/kernel/helpers/chat/client-uid.js';
import { clearAdMessageEntry, openAdMessage, saveAdMessageEntry } from '@/kernel/services/ads/messenger.js';

const props = defineProps({
    entry: { type: Object, required: true },
    maxLength: { type: Number, default: 2200 },
});
const emit = defineEmits(['sent', 'dismiss']);
const { t } = useI18n();
const draft = ref(props.entry.draft || '');
const sending = ref(false);
const error = ref('');
let attempt = props.entry.attempt;

function persistDraft() {
    props.entry.draft = draft.value;
    saveAdMessageEntry(props.entry);
}

function dismiss() {
    persistDraft();
    emit('dismiss');
}

async function send() {
    if (sending.value) return;
    sending.value = true;
    error.value = '';

    const entry = props.entry;
    const content = draft.value.trim();
    if (attempt?.content !== content) attempt = { content, uid: createChatClientUid() };
    entry.attempt = attempt;
    saveAdMessageEntry(entry);

    const sendCurrent = () => colibriAPI().messenger().with({
        chat_id: entry.chat_id,
        ad_context: entry.context,
        client_uid: attempt.uid,
        content: content || null,
    }).sendTo('send-ad-message');

    try {
        let response;
        try {
            response = await sendCurrent();
        } catch (failure) {
            if (failure.response?.status !== 410) throw failure;
            const refreshed = await openAdMessage(entry.adId, entry.placement, null, {
                refresh_chat_id: entry.chat_id,
                refresh_context: entry.context,
            });
            entry.context = refreshed.context;
            entry.card = refreshed.card;
            saveAdMessageEntry(entry);
            response = await sendCurrent();
        }
        clearAdMessageEntry(entry);
        emit('sent', response.data.data);
    } catch (failure) {
        const status = failure.response?.status;
        error.value = t(status === 403 ? 'chat.ad_messenger.recipient_unavailable'
            : status === 404 ? 'chat.ad_messenger.unavailable' : 'chat.ad_messenger.try_again');
    } finally {
        sending.value = false;
    }
}
</script>
