<template>
    <div class="overflow-hidden rounded-xl border border-bord-pr bg-bg-pr">
        <button type="button" class="flex min-h-14 w-full items-center gap-3 px-3 py-2.5 text-left transition-colors hover:bg-fill-fv focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-brand-900 disabled:cursor-wait disabled:opacity-60" aria-haspopup="dialog" v-bind:aria-expanded="isOpen" v-bind:disabled="isSubmitting" v-on:click="$emit('open')">
            <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-fill-fv text-lab-pr2">
                <SvgIcon name="bell-01" type="line" classes="size-5" aria-hidden="true"></SvgIcon>
            </span>
            <span class="min-w-0 flex-1">
                <span class="block text-par-m font-normal text-lab-pr">{{ $t('chat.mute_notifications') }}</span>
                <span class="block text-par-s leading-relaxed text-lab-sc" aria-live="polite">{{ $t(isMuted ? 'chat.notifications_muted_status' : 'chat.notifications_on_status') }}</span>
            </span>
            <SvgIcon name="chevron-right" classes="size-4 shrink-0 text-lab-sc" aria-hidden="true"></SvgIcon>
        </button>
        <div v-if="isMuted" class="border-t border-bord-pr">
            <button type="button" class="flex min-h-11 w-full items-center gap-3 px-3 py-2 text-left text-par-m font-normal text-lab-pr2 hover:bg-fill-fv focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-brand-900 disabled:opacity-50" v-bind:disabled="isSubmitting" v-on:click="$emit('unmute')">
                <span class="flex w-9 shrink-0 justify-center">
                    <SvgIcon name="bell-01" type="line" classes="size-4" aria-hidden="true"></SvgIcon>
                </span>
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
