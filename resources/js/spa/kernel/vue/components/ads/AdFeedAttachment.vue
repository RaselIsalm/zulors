<template>
    <div v-if="adData.cta_enabled && (preview || adData.click_url)" class="ad-feed-attachment border-y border-bord-pr bg-fill-fv px-4 py-2">
        <AdPlacementCta :ad-data="adData" :preview="preview" :aria-busy="navigation?.openingMessage.value || undefined" @activate="activate" />
        <div class="min-w-0">
            <p class="line-clamp-2 break-words text-sm font-semibold leading-5 text-lab-pr2">{{ adData.headline || adData.title }}</p>
            <p v-if="adData.public_tag" class="break-words text-xs text-lab-sc">{{ adData.public_tag }}</p>
        </div>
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

.ad-feed-attachment > :first-child {
    flex-shrink: 0;
    max-width: 60%;
}

@media (max-width: 375px) {
    .ad-feed-attachment { flex-direction: column; align-items: flex-start; }
    .ad-feed-attachment > :first-child { max-width: 100%; }
}
</style>
