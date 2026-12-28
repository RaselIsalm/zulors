<template>
    <div v-if="adData.headline || adData.title || (adData.cta_enabled && (preview || adData.click_url))" class="ad-feed-attachment border-y border-bord-pr bg-fill-fv px-4 py-2">
        <div class="min-w-0 flex-1">
            <p class="line-clamp-2 break-words text-sm font-semibold leading-5 text-lab-pr2">{{ adData.headline || adData.title }}</p>
            <p v-if="adData.public_tag" class="break-words text-xs text-lab-sc">{{ adData.public_tag }}</p>
        </div>
        <AdPlacementCta v-if="adData.cta_enabled && (preview || adData.click_url)" :ad-data="adData" :preview="preview" :aria-busy="navigation?.openingMessage.value || undefined" @activate="activate" />
    </div>
</template>

<script setup>
import { useAdMessageNavigation } from '@/kernel/services/ads/messenger.js';
import AdPlacementCta from './AdPlacementCta.vue';

const props = defineProps({ adData: { type: Object, required: true }, preview: Boolean });
const emit = defineEmits(['activate']);
const navigation = props.preview ? null : useAdMessageNavigation();

function activate(event) {
    if (props.preview) emit('activate', event);
    else navigation.openMessage(event, props.adData);
}
</script>

<style scoped>
.ad-feed-attachment {
    display: flex;
    min-height: 4rem;
    align-items: center;
    gap: .75rem;
}

.ad-feed-attachment > :last-child:not(:first-child) {
    flex-shrink: 0;
    max-width: 60%;
}
</style>
