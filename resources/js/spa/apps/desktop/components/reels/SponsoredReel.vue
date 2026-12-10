<template>
    <div ref="reelRoot" v-if="isPostCreative" class="relative h-full snap-start snap-always overflow-hidden bg-black text-white">
        <ReelItem
            v-bind:postData="adData.placement_creative?.source_post || adData.source_post"
            v-bind:active="active"
            isNear
            v-bind:distanceFromActive="0"
            v-bind:position="0"
            v-bind:feedSessionId="''"
            v-bind:sponsoredAdId="Number(adData.id)"
            v-bind:sponsoredAd="adData"
            v-on:hide-ad="$emit('hide')"
        ></ReelItem>
    </div>
    <section ref="reelRoot" v-else class="relative flex h-[100dvh] min-h-[100dvh] snap-start snap-always items-center justify-center gap-5 overflow-hidden bg-black px-16 text-white">
        <div style="container-type:size" class="relative aspect-[9/16] w-[min(520px,56.25dvh,calc(100vw-150px))] max-h-[calc(100dvh-40px)] overflow-hidden rounded-lg border border-white/15 bg-black shadow-2xl">
            <AdMediaSequence :items="items" :active="active && !commentsOpen" :alt="adData.headline || adData.title" reel
                :presentation="adData.media_presentation" :presentation-asset-id="items[0]?.id"
                @playing="handlePlaying" @timeupdate="handleTimeUpdate" @ended="handleEnded" />
            <AdReelOverlay v-bind:adData="adData" v-on:hide="$emit('hide')"></AdReelOverlay>
        </div>
        <div class="z-20 flex flex-col items-center gap-4">
            <button type="button" v-on:click.stop="recordSocialEvent('like')" class="flex flex-col items-center gap-1"><SvgIcon name="heart-rounded" type="line" classes="size-8"></SvgIcon><span class="text-xs">{{ engagementState.counts.likes }}</span></button>
            <button type="button" v-on:click.stop="recordSocialEvent('comment')" class="flex flex-col items-center gap-1"><SvgIcon name="message-circle-02" type="line" classes="size-8"></SvgIcon><span class="text-xs">{{ engagementState.counts.comments }}</span></button>
            <button type="button" v-on:click.stop="recordSocialEvent('share')" class="flex flex-col items-center gap-1"><SvgIcon name="share-06" type="line" classes="size-8"></SvgIcon><span class="text-xs">{{ engagementState.counts.shares }}</span></button>
            <button type="button" v-on:click.stop="recordSocialEvent('save')" class="flex flex-col items-center gap-1"><SvgIcon name="bookmark" type="line" classes="size-8"></SvgIcon><span class="text-xs">{{ engagementState.counts.saves }}</span></button>
        </div>
        <AdCommentsDialog v-if="commentsOpen" v-bind:adData="adData" placement="reels" v-on:close="commentsOpen = false" v-on:updated="updateCounts"></AdCommentsDialog>
    </section>
</template>

<script>
import { useSponsoredReel } from '@/kernel/services/ads/sponsored-reel.js';
import { shareSponsoredAd } from '@/kernel/services/ads/sponsored-social.js';
import { defineComponent, ref } from 'vue';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
import AdMediaSequence from '@/kernel/vue/components/ads/AdMediaSequence.vue';
import ReelItem from '@D/components/reels/ReelItem.vue';
import AdReelOverlay from '@/kernel/vue/components/ads/AdReelOverlay.vue';
import AdCommentsDialog from '@/kernel/vue/components/ads/AdCommentsDialog.vue';
import SvgIcon from '@/kernel/vue/components/icons/SvgIcon.vue';

export default defineComponent({
    components: {
        ReelItem, AdReelOverlay, AdCommentsDialog, AdMediaSequence, SvgIcon
    },
    emits: ['hide'],
    props: {
        adData: { type: Object, required: true },
        active: { type: Boolean, default: false }
    },
    setup(props) {
        const reelRoot = ref(null);
        const commentsOpen = ref(false);
        const engagementState = ref({
            counts: { ...(props.adData.engagement_counts || { likes: 0, comments: 0, shares: 0, saves: 0 }) },
            viewer: { ...(props.adData.viewer_engagement || { liked: false, saved: false }) }
        });

        const sendEvent = (eventType, payload = {}) => colibriAPI().ads()
            .params({ placement: 'reels' })
            .with({ event_type: eventType, delivery_id: props.adData.delivery_id, ...payload })
            .sendTo(`event/${props.adData.id}`)
            .catch(() => {});

        const reel = useSponsoredReel(props, reelRoot, sendEvent);

        const pendingEngagements = new Set();
        const recordSocialEvent = (eventType) => {
            if (eventType === 'like' || eventType === 'save') {
                if (pendingEngagements.has(eventType)) return;
                const field = eventType === 'like' ? 'liked' : 'saved';
                const total = eventType === 'like' ? 'likes' : 'saves';
                const previous = Boolean(engagementState.value.viewer[field]);
                const oldCount = Number(engagementState.value.counts[total] || 0);
                pendingEngagements.add(eventType);
                engagementState.value.viewer[field] = !previous;
                engagementState.value.counts[total] = Math.max(0, oldCount + (previous ? -1 : 1));
                return colibriAPI().ads().params({ placement: 'reels' })
                    .with({ type: eventType, active: !previous, delivery_id: props.adData.delivery_id })
                    .sendTo(`engage/${props.adData.id}`).then((response) => {
                        engagementState.value.counts = { ...engagementState.value.counts, ...response.data.data.counts };
                        engagementState.value.viewer[field] = response.data.data.active;
                    }).catch(() => {
                        engagementState.value.viewer[field] = previous;
                        engagementState.value.counts[total] = oldCount;
                    }).finally(() => pendingEngagements.delete(eventType));
            }
            if (eventType === 'comment') {
                commentsOpen.value = true;
                return;
            }
            if (eventType === 'share') {
                return shareSponsoredAd(props.adData, 'reels').then(shared => {
                    if (shared) engagementState.value.counts.shares = Number(engagementState.value.counts.shares || 0) + 1;
                });
            }
            return sendEvent(eventType);
        };
        const updateCounts = (counts) => {
            engagementState.value.counts = { ...engagementState.value.counts, ...counts };
        };
        return { ...reel, reelRoot, recordSocialEvent, engagementState, commentsOpen, updateCounts };
    }
});
</script>
