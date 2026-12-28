<template>
    <div v-show="!(adData.engagement_post || adData.source_post)?.meta?.engagement_unavailable" ref="adRoot" :data-campaign-id="adData.id" data-campaign-placement="feed">
        <TimelinePublication
            v-if="adData.engagement_post || adData.source_post"
            v-bind:postData="adData.engagement_post || adData.source_post"
            v-bind:sponsoredAdData="adData"
            source="sponsored_ad"
            feedType="for_you"
            v-bind:sponsoredAdId="Number(adData.id)"
            v-on:hide-ad="$emit('hide')"
        >
            <template v-if="adData.source_type !== 'post'" #sponsored-content>
                <p v-if="adData.primary_text" class="whitespace-pre-line px-4 pb-3 text-sm">{{ adData.primary_text }}</p>
                <div class="-mx-4"><AdFeedMedia v-bind:adData="adData"></AdFeedMedia></div>
            </template>
            <template #sponsored-cta>
                <AdFeedAttachment v-bind:adData="adData"></AdFeedAttachment>
            </template>
        </TimelinePublication>
        <AdFeedCreative v-else v-bind:adData="adData" v-on:hide="$emit('hide')"></AdFeedCreative>
    </div>
</template>

<script>
import { defineComponent, ref } from 'vue';
import TimelinePublication from '@D/components/timeline/feed/TimelinePublication.vue';
import AdFeedMedia from '@/kernel/vue/components/ads/AdFeedMedia.vue';
import AdFeedAttachment from '@/kernel/vue/components/ads/AdFeedAttachment.vue';
import AdFeedCreative from '@/kernel/vue/components/ads/AdFeedCreative.vue';
import { useAdViewability } from '@/kernel/services/media/ad-viewability.js';

export default defineComponent({
    emits: ['hide'],
    props: {
        adData: { type: Object, required: true }
    },
    components: {
        TimelinePublication,
        AdFeedAttachment,
        AdFeedMedia,
        AdFeedCreative
    },
    setup(props) {
        const adRoot = ref(null);
        useAdViewability(adRoot, () => props.adData, 'feed');
        return { adRoot };
    }
});
</script>
