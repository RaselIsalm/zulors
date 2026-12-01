<template>
    <TransitionRoot appear as="template" v-bind:show="isOpen">
        <Dialog as="div" class="relative z-[120] font-sans" v-on:close="close">
            <TransitionChild as="template" enter="duration-150 ease-out motion-reduce:duration-0" enter-from="opacity-0" enter-to="opacity-100" leave="duration-150 ease-in motion-reduce:duration-0" leave-from="opacity-100" leave-to="opacity-0">
                <div class="fixed inset-0 bg-black/25" aria-hidden="true"></div>
            </TransitionChild>

            <div class="chat-mute-viewport fixed inset-0 flex items-center justify-center p-4">
                <TransitionChild as="template" enter="transition duration-150 ease-out motion-reduce:transition-none" enter-from="opacity-0 scale-95 motion-reduce:scale-100" enter-to="opacity-100 scale-100" leave="transition duration-150 ease-in motion-reduce:transition-none" leave-from="opacity-100 scale-100" leave-to="opacity-0 scale-95 motion-reduce:scale-100">
                    <DialogPanel class="max-h-full w-full max-w-[420px] overflow-y-auto rounded-2xl border border-bord-pr bg-bg-pr p-4 text-lab-pr shadow-sm sm:p-5" v-bind:aria-busy="isSubmitting">
                        <div class="mb-3 flex items-center justify-between">
                            <span class="flex size-11 items-center justify-center rounded-xl border border-bord-pr bg-fill-fv text-lab-pr2">
                                <SvgIcon name="bell-01" type="line" classes="size-6" aria-hidden="true"></SvgIcon>
                            </span>
                            <button type="button" class="flex size-11 items-center justify-center rounded-lg text-lab-sc hover:bg-fill-qt focus-visible:outline-2 focus-visible:outline-brand-900 disabled:opacity-50" v-bind:aria-label="$t('labels.close')" v-bind:disabled="isSubmitting" v-on:click="close">
                                <span class="text-2xl font-normal leading-none" aria-hidden="true">×</span>
                            </button>
                        </div>
                        <DialogTitle class="text-par-l font-medium leading-snug">{{ $t('chat.mute_notifications') }}</DialogTitle>
                        <DialogDescription class="mt-1.5 text-par-s leading-relaxed text-lab-sc">{{ $t('chat.mute_notifications_description') }}</DialogDescription>

                        <fieldset class="mt-4 min-w-0 space-y-1" v-bind:disabled="isSubmitting">
                            <legend class="sr-only">{{ $t('chat.choose_mute_duration') }}</legend>
                            <label v-for="option in durations" v-bind:key="option.minutes" class="flex min-h-11 items-center gap-3 rounded-lg border px-3 py-2 transition-colors has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-1 has-[:focus-visible]:outline-brand-900" v-bind:class="[selectedMinutes === option.minutes ? 'border-edge-pr bg-fill-qt' : 'border-transparent hover:bg-fill-fv', isSubmitting ? 'cursor-wait opacity-60' : 'cursor-pointer']">
                                <input v-model="selectedMinutes" type="radio" name="chat-mute-duration" v-bind:value="option.minutes" class="sr-only">
                                <SvgIcon v-bind:name="option.icon" type="line" classes="size-5 shrink-0 text-lab-sc" aria-hidden="true"></SvgIcon>
                                <span class="min-w-0 flex-1 text-par-m font-normal">{{ $t(option.label) }}</span>
                                <span class="flex size-4 shrink-0 items-center justify-center rounded-full border" v-bind:class="selectedMinutes === option.minutes ? 'border-lab-pr2 text-lab-pr' : 'border-edge-pr'" aria-hidden="true">
                                    <SvgIcon v-if="selectedMinutes === option.minutes" name="check" classes="size-3"></SvgIcon>
                                </span>
                            </label>
                        </fieldset>

                        <div class="mt-3 flex flex-wrap justify-end gap-2 border-t border-bord-pr pt-3">
                            <button type="button" class="flex min-h-11 items-center justify-center gap-1.5 rounded-lg px-3 py-2 text-par-m font-normal text-lab-pr2 hover:bg-fill-fv focus-visible:outline-2 focus-visible:outline-brand-900 disabled:opacity-50" v-bind:disabled="isSubmitting" v-on:click="close">
                                <span class="text-lg leading-none" aria-hidden="true">×</span>
                                {{ $t('labels.cancel') }}
                            </button>
                            <button type="button" class="flex min-h-11 items-center justify-center gap-2 rounded-lg border border-bord-pr bg-fill-qt px-3 py-2 text-par-m font-normal text-lab-pr hover:bg-fill-tr focus-visible:outline-2 focus-visible:outline-brand-900 disabled:cursor-not-allowed disabled:opacity-50" v-bind:disabled="selectedMinutes === null || isSubmitting" v-on:click="confirm">
                                <span v-if="isSubmitting" class="size-4 shrink-0 animate-spin rounded-full border-2 border-bord-pr border-t-current motion-reduce:animate-none" aria-hidden="true"></span>
                                <SvgIcon v-else name="bell-01" type="line" classes="size-4 shrink-0" aria-hidden="true"></SvgIcon>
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
    { minutes: 60, label: 'chat.mute_one_hour', icon: 'clock-check' },
    { minutes: 480, label: 'chat.mute_eight_hours', icon: 'moon-02' },
    { minutes: 10080, label: 'chat.mute_one_week', icon: 'calendar-check-01' },
    { minutes: 43200, label: 'chat.mute_thirty_days', icon: 'calendar-check-01' },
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
