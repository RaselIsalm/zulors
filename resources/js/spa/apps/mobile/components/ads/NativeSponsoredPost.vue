<template>
    <div ref="adRoot">
        <TimelinePublication
            v-if="adData.source_type === 'post' && adData.source_post"
            v-bind:postData="adData.source_post"
            v-bind:sponsoredAdData="adData"
            source="sponsored_ad"
            feedType="for_you"
            v-bind:sponsoredAdId="Number(adData.id)"
            v-on:hide-ad="$emit('hide')"
        >
            <template #sponsored-cta>
                <AdFeedAttachment v-bind:adData="adData"></AdFeedAttachment>
            </template>
        </TimelinePublication>
        <AdFeedCreative v-else v-bind:adData="adData" v-on:hide="$emit('hide')" @open-images="openImages"></AdFeedCreative>
    </div>
</template>

<script>
import { defineComponent, ref } from 'vue';
import TimelinePublication from '@M/components/timeline/feed/TimelinePublication.vue';
import AdFeedAttachment from '@/kernel/vue/components/ads/AdFeedAttachment.vue';
import AdFeedCreative from '@/kernel/vue/components/ads/AdFeedCreative.vue';
import { useLightboxStore } from '@M/store/lightbox/lightbox.store.js';
import { useAdViewability } from '@/kernel/services/media/ad-viewability.js';

export default defineComponent({
    emits: ['hide'],
    props: {
        adData: { type: Object, required: true }
    },
    components: {
        TimelinePublication,
        AdFeedAttachment,
        AdFeedCreative
    },
    setup(props) {
        const adRoot = ref(null);
        const lightbox = useLightboxStore();
        const openImages = (images) => lightbox.add({
            albumName: props.adData.advertiser?.name || props.adData.title,
            date: null,
            images,
        });
        useAdViewability(adRoot, () => props.adData, 'feed');
        return { adRoot, openImages };
    }
});
</script>
