<template>
    <AdCreativeMedia v-if="adData.creative_items?.length" :items="adData.creative_items" :alt="adData.headline || adData.title" />
    <AdImageViewer v-else-if="adData.media_items?.length > 1" :items="adData.media_items" :alt="adData.headline || adData.title" post-layout />
    <AdFeedVideo v-else-if="adData.media_type === 'video' && adData.video_url" :key="adData.video_url"
        :source="adData.video_url" :poster="poster" :metadata="adData.media_metadata" :autoplay-when-visible="!preview" />
    <div v-else-if="mediaUrl" class="relative w-full overflow-hidden" :style="imageFrameStyle">
        <img :key="mediaUrl" class="absolute inset-0 size-full object-cover" :src="mediaUrl" :srcset="adData.media_srcset || undefined"
            sizes="(max-width: 640px) 100vw, 640px" :alt="adData.headline || adData.title" @load="readImage">
    </div>
</template>

<script setup>
import { computed, ref } from 'vue';
import { campaignFeedImageStyle } from '@/kernel/services/media/ad-presentation.js';
import AdCreativeMedia from './AdCreativeMedia.vue';
import AdFeedVideo from './AdFeedVideo.vue';
import AdImageViewer from './AdImageViewer.vue';

const props = defineProps({ adData: { type: Object, required: true }, preview: Boolean });
const mediaUrl = computed(() => props.adData.media_url || props.adData.preview_image_url);
const poster = computed(() => props.adData.thumbnail_url || props.adData.preview_image_url);
const dimensions = ref(null);
const imageFrameStyle = computed(() => campaignFeedImageStyle(
    { metadata: props.adData.media_metadata }, dimensions.value?.url === mediaUrl.value ? dimensions.value : null,
));

function readImage({ target }) {
    dimensions.value = { url: target.src, width: target.naturalWidth, height: target.naturalHeight };
}
</script>
