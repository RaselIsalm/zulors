<template>
    <div ref="reelRoot" v-if="adData.engagement_post || adData.placement_creative?.source_post || adData.source_post" class="relative h-full snap-start snap-always overflow-hidden bg-black text-white">
        <ReelItem
            v-bind:postData="adData.engagement_post || adData.placement_creative?.source_post || adData.source_post"
            v-bind:active="active"
            isNear
            v-bind:distanceFromActive="0"
            v-bind:position="0"
            v-bind:feedSessionId="''"
            v-bind:sponsoredAdId="Number(adData.id)"
            v-bind:sponsoredAd="adData"
            v-on:hide-ad="$emit('hide')"
        >
            <template v-if="!isPostCreative" #sponsored-media="{ playing }">
                <AdMediaSequence :key="adData.delivery_id" :items="items" :active="playing" :alt="adData.headline || adData.title" reel
                    :presentation="adData.media_presentation" :presentation-asset-id="items[0]?.id"
                    @playing="handlePlaying" @timeupdate="handleTimeUpdate" @ended="handleEnded" />
            </template>
        </ReelItem>
    </div>
    <section ref="reelRoot" v-else class="relative flex h-[100dvh] min-h-[100dvh] snap-start snap-always items-center justify-center gap-5 overflow-hidden bg-black px-16 text-white">
        <div style="container-type:size" class="relative aspect-[9/16] w-[min(520px,56.25dvh,calc(100vw-150px))] max-h-[calc(100dvh-40px)] overflow-hidden rounded-lg border border-white/15 bg-black shadow-2xl">
            <AdMediaSequence :items="items" :active="active" :alt="adData.headline || adData.title" reel
                :presentation="adData.media_presentation" :presentation-asset-id="items[0]?.id"
                @playing="handlePlaying" @timeupdate="handleTimeUpdate" @ended="handleEnded" />
            <AdReelOverlay v-bind:adData="adData" v-on:hide="$emit('hide')"></AdReelOverlay>
        </div>
    </section>
</template>

<script>
import { useSponsoredReel } from '@/kernel/services/ads/sponsored-reel.js';
import { defineComponent, ref } from 'vue';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
import AdMediaSequence from '@/kernel/vue/components/ads/AdMediaSequence.vue';
import ReelItem from '@D/components/reels/ReelItem.vue';
import AdReelOverlay from '@/kernel/vue/components/ads/AdReelOverlay.vue';

export default defineComponent({
    components: {
        ReelItem, AdReelOverlay, AdMediaSequence
    },
    emits: ['hide'],
    props: {
        adData: { type: Object, required: true },
        active: { type: Boolean, default: false }
    },
    setup(props) {
        const reelRoot = ref(null);
        const sendEvent = (eventType, payload = {}) => colibriAPI().ads()
            .params({ placement: 'reels' })
            .with({ event_type: eventType, delivery_id: props.adData.delivery_id, ...payload })
            .sendTo(`event/${props.adData.id}`)
            .catch(() => {});

        const reel = useSponsoredReel(props, reelRoot, sendEvent);

        return { ...reel, reelRoot };
    }
});
</script>
