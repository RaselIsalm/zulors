<template>
    <TransitionRoot appear as="template" v-bind:show="isOpen">
        <Dialog as="div" class="relative z-[120] font-sans" v-on:close="close">
            <TransitionChild as="template" enter="duration-150 ease-out motion-reduce:duration-0" enter-from="opacity-0" enter-to="opacity-100" leave="duration-150 ease-in motion-reduce:duration-0" leave-from="opacity-100" leave-to="opacity-0">
                <div class="fixed inset-0 bg-black/40 backdrop-blur-xs" aria-hidden="true"></div>
            </TransitionChild>

            <div class="chat-mute-viewport fixed inset-0 flex items-center justify-center p-4">
                <TransitionChild as="template" enter="transition duration-150 ease-out motion-reduce:transition-none" enter-from="opacity-0 scale-95 motion-reduce:scale-100" enter-to="opacity-100 scale-100" leave="transition duration-150 ease-in motion-reduce:transition-none" leave-from="opacity-100 scale-100" leave-to="opacity-0 scale-95 motion-reduce:scale-100">
                    <DialogPanel class="relative max-h-full w-full max-w-[420px] overflow-y-auto rounded-3xl border border-bord-card bg-bg-pr p-5 text-lab-pr shadow-2xl sm:p-6" v-bind:aria-busy="isSubmitting">
                        <button type="button" class="absolute right-3 top-3 flex size-11 items-center justify-center rounded-full text-lab-sc hover:bg-fill-qt focus-visible:outline-2 focus-visible:outline-brand-900 disabled:opacity-50" v-bind:aria-label="$t('labels.close')" v-bind:disabled="isSubmitting" v-on:click="close">
                            <SvgIcon name="x-close" type="line" classes="size-5" aria-hidden="true"></SvgIcon>
                        </button>

                        <div class="mb-4 flex size-12 items-center justify-center rounded-2xl bg-brand-900/10 text-brand-900">
                            <SvgIcon name="bell-01" type="line" classes="size-6" aria-hidden="true"></SvgIcon>
                        </div>
                        <DialogTitle class="pr-6 text-title-3 font-semibold leading-snug">{{ $t('chat.mute_notifications') }}</DialogTitle>
                        <DialogDescription class="mt-2 text-par-s leading-relaxed text-lab-sc">{{ $t('chat.mute_notifications_description') }}</DialogDescription>

                        <fieldset class="mt-5 space-y-2" v-bind:disabled="isSubmitting">
                            <legend class="sr-only">{{ $t('chat.choose_mute_duration') }}</legend>
                            <label v-for="option in durations" v-bind:key="option.minutes" class="flex min-h-12 cursor-pointer items-center gap-3 rounded-xl border px-4 py-3 transition-colors focus-within:outline-2 focus-within:outline-offset-2 focus-within:outline-brand-900" v-bind:class="[selectedMinutes === option.minutes ? 'border-brand-900 bg-brand-900/10' : 'border-bord-pr bg-bg-pr hover:bg-fill-qt', isSubmitting ? 'cursor-wait opacity-60' : '']">
                                <input v-model="selectedMinutes" type="radio" name="chat-mute-duration" v-bind:value="option.minutes" class="sr-only">
                                <span class="flex-1 text-par-m font-medium">{{ $t(option.label) }}</span>
                                <span class="flex size-5 shrink-0 items-center justify-center rounded-full border" v-bind:class="selectedMinutes === option.minutes ? 'border-brand-900 bg-brand-900 text-white' : 'border-edge-pr'" aria-hidden="true">
                                    <svg v-if="selectedMinutes === option.minutes" class="size-3" viewBox="0 0 16 16" fill="none"><path d="m3 8 3 3 7-7" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" /></svg>
                                </span>
                            </label>
                        </fieldset>

                        <div class="mt-6 flex gap-3">
                            <button type="button" class="min-h-11 rounded-xl bg-fill-qt px-4 py-3 text-par-m font-medium text-lab-pr2 hover:bg-fill-tr focus-visible:outline-2 focus-visible:outline-brand-900 disabled:opacity-50" v-bind:disabled="isSubmitting" v-on:click="close">{{ $t('labels.cancel') }}</button>
                            <button type="button" class="flex min-h-11 flex-1 items-center justify-center gap-2 rounded-xl bg-brand-900 px-4 py-3 text-par-m font-semibold text-white transition-opacity hover:opacity-90 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-900 disabled:cursor-not-allowed disabled:opacity-50" v-bind:disabled="selectedMinutes === null || isSubmitting" v-on:click="confirm">
                                <span v-if="isSubmitting" class="size-4 shrink-0 animate-spin rounded-full border-2 border-white/30 border-t-white motion-reduce:animate-none" aria-hidden="true"></span>
                                <span aria-live="polite">{{ $t(isSubmitting ? 'chat.saving_notification_settings' : 'chat.mute_notifications') }}</span>
                            </button>
                        </div>
                    </DialogPanel>
                </TransitionChild>
            </div>
        </Dialog>
    </TransitionRoot>
</template>

<script setup>
import { ref, watch } from 'vue';
import { Dialog, DialogPanel, DialogTitle, DialogDescription, TransitionRoot, TransitionChild } from '@headlessui/vue';

const props = defineProps({
    isOpen: { type: Boolean, default: false },
    isSubmitting: { type: Boolean, default: false },
});
const emit = defineEmits(['close', 'confirm']);
const selectedMinutes = ref(null);
const durations = [
    { minutes: 60, label: 'chat.mute_one_hour' },
    { minutes: 480, label: 'chat.mute_eight_hours' },
    { minutes: 10080, label: 'chat.mute_one_week' },
    { minutes: 43200, label: 'chat.mute_thirty_days' },
];

watch(() => props.isOpen, (isOpen) => {
    if(isOpen) selectedMinutes.value = null;
});

function close() {
    if(!props.isSubmitting) emit('close');
}

function confirm() {
    if(!props.isSubmitting && selectedMinutes.value !== null) emit('confirm', selectedMinutes.value);
}
</script>

<style scoped>
.chat-mute-viewport {
    padding-top: max(1rem, var(--mobile-safe-top, env(safe-area-inset-top, 0px)));
    padding-bottom: max(1rem, var(--mobile-safe-bottom, env(safe-area-inset-bottom, 0px)));
}
</style>
