<template>
    <component :is="preview ? 'button' : (visualOnly ? 'span' : 'a')"
        :type="preview ? 'button' : undefined"
        :href="preview || visualOnly ? undefined : adData.click_url"
        :target="!preview && !visualOnly && adData.destination_type !== 'zulors_message' ? '_blank' : undefined"
        :rel="preview || visualOnly ? undefined : 'noopener'"
        class="inline-flex min-h-11 max-w-full items-center justify-center gap-2 rounded-xl bg-brand-900 px-4 py-2 text-sm font-medium text-white transition-opacity hover:opacity-90 active:opacity-75"
        @click="activate">
        <SvgIcon v-if="adData.cta_icon" :name="adData.cta_icon" :type="adData.cta_icon === 'whatsapp' ? 'social' : 'line'" classes="size-4 shrink-0" aria-hidden="true" />
        <span class="min-w-0 break-words">{{ adData.cta_text || fallbackLabel }}</span>
    </component>
</template>

<script setup>
import SvgIcon from '@/kernel/vue/components/icons/SvgIcon.vue';

const props = defineProps({
    adData: { type: Object, required: true },
    preview: Boolean,
    visualOnly: Boolean,
    fallbackLabel: { type: String, default: '' },
});
const emit = defineEmits(['activate']);

function activate(event) {
    if (props.visualOnly) return;
    event.stopPropagation();
    emit('activate', event);
}
</script>
