<template>
    <TransitionRoot appear as="template" :show="open">
        <Dialog as="div" class="relative z-[120] font-sans" :initial-focus="closeButton" @close="close">
            <TransitionChild as="template" :enter="instantClose ? 'duration-0' : 'duration-150 ease-out motion-reduce:duration-0'" enter-from="opacity-0" enter-to="opacity-100" :leave="instantClose ? 'duration-0' : 'duration-150 ease-in motion-reduce:duration-0'" leave-from="opacity-100" leave-to="opacity-0">
                <div class="fixed inset-0 bg-black/25" aria-hidden="true"></div>
            </TransitionChild>
            <div class="wallet-dialog-viewport fixed inset-0 flex justify-center p-4" :class="bottomSheet ? 'items-end sm:items-center' : 'items-center'">
                <TransitionChild as="template" :enter="instantClose ? 'transition-none' : 'transition duration-150 ease-out motion-reduce:transition-none'" :enter-from="flat ? 'opacity-0' : 'opacity-0 scale-95 motion-reduce:scale-100'" :enter-to="flat ? 'opacity-100' : 'opacity-100 scale-100'" :leave="instantClose ? 'transition-none' : 'transition duration-150 ease-in motion-reduce:transition-none'" :leave-from="flat ? 'opacity-100' : 'opacity-100 scale-100'" :leave-to="flat ? 'opacity-0' : 'opacity-0 scale-95 motion-reduce:scale-100'">
                    <DialogPanel :class="['flex max-h-full w-full max-w-[420px] flex-col rounded-2xl border border-bord-pr bg-bg-pr p-4 text-lab-pr sm:p-5', flat ? 'shadow-none' : 'shadow-sm', darkActions && 'wallet-dialog-dark-actions']" :aria-busy="busy">
                        <div class="flex shrink-0 items-center justify-between">
                            <span class="inline-flex size-11 items-center justify-center rounded-xl border border-bord-pr bg-fill-fv text-lab-pr2" aria-hidden="true">
                                <SvgIcon :name="icon" type="line" classes="size-6" />
                            </span>
                            <button ref="closeButton" type="button" class="inline-flex size-11 items-center justify-center rounded-lg text-lab-sc hover:bg-fill-qt focus-visible:outline-2 focus-visible:outline-brand-900 disabled:opacity-50"
                                :aria-label="$t('labels.close')" :disabled="busy" @click="close">
                                <SvgIcon name="x" type="solid" classes="size-5" aria-hidden="true" />
                            </button>
                        </div>
                        <DialogTitle class="mt-3 shrink-0 text-par-l font-medium leading-snug">{{ title }}</DialogTitle>
                        <DialogDescription v-if="description" class="mt-1.5 shrink-0 text-par-s leading-relaxed text-lab-sc">{{ description }}</DialogDescription>
                        <div class="mt-4 min-h-0 overflow-y-auto overscroll-contain p-0.5">
                            <slot />
                        </div>
                        <div class="mt-3 flex shrink-0 flex-wrap justify-end gap-2 border-t border-bord-pr pt-3">
                            <slot name="footer">
                                <WalletButton :label="$t('labels.close')" @click="close" />
                            </slot>
                        </div>
                    </DialogPanel>
                </TransitionChild>
            </div>
        </Dialog>
    </TransitionRoot>
</template>

<script setup>
import { ref } from 'vue';
import { Dialog, DialogPanel, DialogTitle, DialogDescription, TransitionRoot, TransitionChild } from '@headlessui/vue';
import SvgIcon from '@/kernel/vue/components/icons/SvgIcon.vue';
import WalletButton from './WalletButton.vue';

const props = defineProps({
    open: { type: Boolean, default: true },
    title: { type: String, required: true },
    icon: { type: String, required: true },
    description: String,
    busy: Boolean,
    bottomSheet: Boolean,
    flat: Boolean,
    instantClose: Boolean,
    darkActions: Boolean,
});
const emit = defineEmits(['close']);
const closeButton = ref(null);

function close() {
    if (!props.busy) emit('close');
}
</script>

<style scoped>
.wallet-dialog-viewport {
    height: var(--app-viewport-height, 100dvh);
    padding-top: max(1rem, var(--mobile-safe-top, env(safe-area-inset-top, 0px)));
    padding-bottom: max(1rem, var(--mobile-safe-bottom, env(safe-area-inset-bottom, 0px)));
}
.wallet-dialog-dark-actions :deep(button) {
    background: #111113 !important;
    border: 1px solid #52525b !important;
    border-radius: .5rem;
    color: #fff !important;
}
.wallet-dialog-dark-actions :deep(button:hover:not(:disabled)) { background: #27272a !important; }
.wallet-dialog-dark-actions :deep(button:disabled) { background: #3f3f46 !important; color: #f4f4f5 !important; opacity: .75; }
.wallet-dialog-dark-actions :deep(button .text-lab-pr),
.wallet-dialog-dark-actions :deep(button .text-lab-pr2),
.wallet-dialog-dark-actions :deep(button .text-lab-sc) { color: #fff !important; }
.wallet-dialog-dark-actions :deep(button .bg-fill-fv) { background: transparent !important; }
.wallet-dialog-dark-actions :deep(button:focus-visible) { outline-color: #a5b4fc; outline-offset: 2px; }
</style>
