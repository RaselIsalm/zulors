<template>
    <button type="button" class="inline-flex size-11 shrink-0 items-center justify-center rounded-lg text-lab-sc hover:bg-fill-fv focus-visible:outline-2 focus-visible:outline-brand-900"
        :aria-label="label" @click="copy">
        <SvgIcon :name="copied ? 'check-circle' : 'copy-06'" :type="copied ? 'solid' : 'line'" classes="size-5" aria-hidden="true" />
    </button>
    <span class="sr-only" role="status">{{ copied ? $t('wallet.copied') : '' }}</span>
</template>

<script setup>
import { onBeforeUnmount, ref } from 'vue';
import SvgIcon from '@/kernel/vue/components/icons/SvgIcon.vue';

const props = defineProps({
    value: { type: String, required: true },
    label: { type: String, required: true },
});
const copied = ref(false);
let reset;

async function copy() {
    try {
        await navigator.clipboard.writeText(props.value);
        copied.value = true;
        clearTimeout(reset);
        reset = setTimeout(() => { copied.value = false; }, 2000);
    } catch {
        toastError(__t('wallet.copy_failed'));
    }
}

onBeforeUnmount(() => clearTimeout(reset));
</script>
