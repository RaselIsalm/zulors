<template>
    <div v-show="!adData.engagement_post?.meta?.engagement_unavailable" ref="root" :data-campaign-id="adData.id" data-campaign-placement="sidebar">
        <AdCompactCreative :ad-data="adData" :ad-label="adLabel" :desktop="desktop"
            :aria-busy="openingMessage || undefined" interactive-cta @activate="openMessage($event, adData)">
            <template v-if="items.length" #media>
                <AdMediaSequence :key="adData.delivery_id" :items="items" :alt="adData.headline || adData.title" />
            </template>
        </AdCompactCreative>
        <AdPostActions :ad-data="adData" :desktop="desktop" />
    </div>
</template>

<script setup>
import AdPostActions from './AdPostActions.vue';
import { computed, ref } from 'vue';
import { useAdMessageNavigation } from '@/kernel/services/ads/messenger.js';
import { useAdViewability } from '@/kernel/services/media/ad-viewability.js';
import AdCompactCreative from './AdCompactCreative.vue';
import AdMediaSequence from './AdMediaSequence.vue';

const props = defineProps({
    adData: { type: Object, required: true },
    adLabel: String,
    desktop: Boolean,
});
const root = ref(null);
const { openMessage, openingMessage } = useAdMessageNavigation();
const items = computed(() => {
    if (props.adData.creative_items?.length) return props.adData.creative_items;
    const { media_type: type, media_url, video_url, thumbnail_url, media_metadata, creative_asset_id: id } = props.adData;
    const source_url = type === 'video' ? video_url : media_url;
    return source_url ? [{ id, type, source_url, thumbnail_url, metadata: media_metadata }] : [];
});
useAdViewability(root, () => props.adData, 'sidebar');
</script>
