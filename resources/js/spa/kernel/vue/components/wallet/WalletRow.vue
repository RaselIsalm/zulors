<template>
    <component :is="tag" :type="tag === 'button' ? 'button' : undefined" :href="href"
        class="flex min-h-14 w-full items-center gap-3 px-3 py-2.5 text-left"
        :class="tag !== 'div' && 'transition-colors hover:bg-fill-fv focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-brand-900'"
    >
        <span class="inline-flex size-9 shrink-0 items-center justify-center rounded-lg bg-fill-fv text-lab-pr2" aria-hidden="true">
            <slot name="icon"><SvgIcon :name="icon" :type="iconType" classes="size-5" /></slot>
        </span>
        <span class="min-w-0 flex-1">
            <span class="block wrap-anywhere text-par-m font-normal text-lab-pr">{{ label }}</span>
            <span v-if="description || $slots.description" class="block wrap-anywhere text-par-s leading-relaxed text-lab-sc">
                <slot name="description">{{ description }}</slot>
            </span>
        </span>
        <slot name="end">
            <SvgIcon v-if="tag !== 'div'" name="chevron-right" classes="size-4 shrink-0 text-lab-sc" aria-hidden="true" />
        </slot>
    </component>
</template>

<script setup>
import { computed } from 'vue';
import SvgIcon from '@/kernel/vue/components/icons/SvgIcon.vue';

const props = defineProps({
    label: { type: String, required: true },
    description: String,
    icon: String,
    iconType: { type: String, default: 'line' },
    href: String,
    actionable: Boolean,
});

const tag = computed(() => props.href ? 'a' : props.actionable ? 'button' : 'div');
</script>
