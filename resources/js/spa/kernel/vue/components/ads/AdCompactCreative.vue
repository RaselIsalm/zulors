<template>
    <div :class="desktop ? 'overflow-hidden rounded-xl border border-bord-pr' : ''">
        <div class="relative overflow-hidden">
            <slot name="media">
                <img v-if="adData.compact_media_url || adData.preview_image_url"
                    :src="adData.compact_media_url || adData.preview_image_url" :alt="adData.headline || adData.title"
                    class="w-full" decoding="async">
            </slot>
            <span class="absolute top-3 left-3 rounded-full bg-black/40 px-2.5 py-1.5 text-xs leading-none text-white">
                {{ adLabel }} · Sponsored
            </span>
        </div>
        <div class="p-4">
            <div class="flex items-center gap-2">
                <h4 class="min-w-0 flex-1 break-words text-par-l font-semibold text-lab-pr">{{ adData.headline || adData.title }}</h4>
                <AdPlacementCta v-if="adData.cta_enabled && (preview || adData.click_url)" class="max-w-[60%] shrink-0"
                    :ad-data="adData" :preview="preview" :visual-only="!preview && !interactiveCta" :fallback-label="desktop ? 'Learn more' : ''"
                    @activate="$emit('activate', $event)" />
            </div>
            <p v-if="caption" class="mt-1 break-words text-par-s text-lab-sc">{{ caption }}</p>
        </div>
    </div>
</template>

<script setup>
import { computed } from 'vue';
import AdPlacementCta from './AdPlacementCta.vue';

const props = defineProps({
    adData: { type: Object, required: true },
    desktop: Boolean,
    preview: Boolean,
    interactiveCta: Boolean,
    adLabel: { type: String, default: 'Ad' },
});
defineEmits(['activate']);
const caption = computed(() => props.desktop ? props.adData.content : (props.adData.primary_text || props.adData.content));
</script>
