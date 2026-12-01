<template>
    <div class="overflow-hidden rounded-2xl border border-bord-pr bg-bg-pr">
        <button type="button" class="flex min-h-20 w-full items-center gap-3 p-4 text-left transition-colors hover:bg-fill-fv focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-brand-900 disabled:cursor-wait disabled:opacity-60" aria-haspopup="dialog" v-bind:aria-expanded="isOpen" v-bind:disabled="isSubmitting" v-on:click="$emit('open')">
            <span class="flex size-11 shrink-0 items-center justify-center rounded-2xl bg-brand-900/10 text-brand-900">
                <SvgIcon name="bell-01" type="line" classes="size-5" aria-hidden="true"></SvgIcon>
            </span>
            <span class="min-w-0 flex-1">
                <span class="block text-par-m font-semibold text-lab-pr">{{ $t('chat.mute_notifications') }}</span>
                <span class="mt-1 block text-par-s leading-relaxed text-lab-sc" aria-live="polite">{{ $t(isMuted ? 'chat.notifications_muted_status' : 'chat.notifications_on_status') }}</span>
            </span>
            <SvgIcon name="chevron-right" type="line" classes="size-5 shrink-0 text-lab-sc" aria-hidden="true"></SvgIcon>
        </button>
        <div v-if="isMuted" class="border-t border-bord-pr px-4 py-1">
            <button type="button" class="min-h-11 w-full rounded-lg px-2 py-2 text-par-s font-semibold text-brand-900 hover:bg-fill-fv focus-visible:outline-2 focus-visible:outline-brand-900 disabled:opacity-50" v-bind:disabled="isSubmitting" v-on:click="$emit('unmute')">
                {{ $t(isSubmitting ? 'chat.saving_notification_settings' : 'chat.unmute_notifications') }}
            </button>
        </div>
    </div>
    <ChatMuteDialog v-bind:isOpen="isOpen" v-bind:isSubmitting="isSubmitting" v-on:close="$emit('close')" v-on:confirm="$emit('confirm', $event)"></ChatMuteDialog>
</template>

<script setup>
import ChatMuteDialog from './ChatMuteDialog.vue';

defineProps({
    isOpen: { type: Boolean, default: false },
    isMuted: { type: Boolean, default: false },
    isSubmitting: { type: Boolean, default: false },
});
defineEmits(['open', 'close', 'confirm', 'unmute']);
</script>
