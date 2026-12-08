<template>
    <button class="inline-flex min-h-11 max-w-full items-center justify-center gap-2 rounded-lg border px-3 py-2 text-par-m font-normal focus-visible:outline-2 focus-visible:outline-brand-900 disabled:cursor-not-allowed disabled:opacity-50"
        :class="secondary ? 'border-transparent text-lab-pr2 hover:bg-fill-fv' : 'border-bord-pr bg-fill-qt text-lab-pr hover:bg-fill-tr'"
        :type="type" :form="form" :disabled="disabled || busy">
        <span v-if="busy" class="size-4 shrink-0 animate-spin rounded-full border-2 border-bord-pr border-t-current motion-reduce:animate-none" aria-hidden="true"></span>
        <SvgIcon v-else-if="icon" :name="icon" type="line" classes="size-4 shrink-0" aria-hidden="true" />
        <span aria-live="polite">{{ busy ? $t('labels.loading') : label }}</span>
    </button>
</template>

<script setup>
import SvgIcon from '@/kernel/vue/components/icons/SvgIcon.vue';

defineProps({
    label: { type: String, required: true },
    icon: String,
    type: { type: String, default: 'button' },
    form: String,
    secondary: Boolean,
    busy: Boolean,
    disabled: Boolean,
});
</script>
