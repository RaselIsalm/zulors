<template>
    <article class="border-b border-bord-tr bg-bg-pr text-lab-pr2">
        <div class="flex items-center gap-3 px-4 pt-4">
            <RouterLink v-if="!preview && advertiser.username" v-bind:to="{ name: 'profile_index', params: { id: advertiser.username } }" class="flex min-w-0 flex-1 items-center gap-3">
                <img class="size-10 shrink-0 rounded-full object-cover" v-bind:src="author.avatar_url" alt="">
                <span class="min-w-0">
                    <strong class="flex items-center gap-1 truncate text-sm">
                        <span class="truncate">{{ author.name }}</span>
                        <VerificationBadge v-if="author.verified" size="xs" />
                    </strong>
                    <small class="text-lab-sc">{{ labels.ad || 'Ad' }} · {{ labels.sponsored || 'Sponsored' }}</small>
                </span>
            </RouterLink>
            <div v-else class="flex min-w-0 flex-1 items-center gap-3">
                <img class="size-10 shrink-0 rounded-full object-cover" v-bind:src="author.avatar_url" alt="">
                <span class="min-w-0">
                    <strong class="flex items-center gap-1 truncate text-sm">
                        <span class="truncate">{{ author.name }}</span>
                        <VerificationBadge v-if="author.verified" size="xs" />
                    </strong>
                    <small class="text-lab-sc">{{ labels.ad || 'Ad' }} · {{ labels.sponsored || 'Sponsored' }}</small>
                </span>
            </div>
            <AdDisclosureMenu v-if="!preview" v-bind:adData="adData" placement="feed" v-on:hide="$emit('hide')"></AdDisclosureMenu>
        </div>
        <div v-if="caption" class="px-4 py-3 text-sm leading-6">
            <p v-bind:class="expanded ? 'whitespace-pre-line' : 'line-clamp-3 whitespace-pre-line'">{{ caption }}</p>
            <button v-if="caption.length > 150" type="button" class="font-semibold text-lab-sc" :aria-expanded="expanded" v-on:click="expanded = !expanded">{{ expanded ? (labels.see_less || 'See less') : (labels.see_more || 'See more') }}</button>
        </div>
        <slot name="media">
            <AdCreativeMedia v-if="adData.creative_items?.length" :items="adData.creative_items" :alt="adData.headline || adData.title" />
            <AdImageViewer v-else-if="adData.media_items?.length > 1" :items="adData.media_items" :alt="adData.headline || adData.title" post-layout />
            <AdFeedVideo v-else-if="adData.media_type === 'video' && adData.video_url" :key="adData.video_url"
                :source="adData.video_url" :poster="poster" :metadata="adData.media_metadata" :autoplay-when-visible="!preview" />
            <div v-else-if="mediaUrl" class="relative w-full overflow-hidden" :style="imageFrameStyle">
                <img :key="mediaUrl" class="absolute inset-0 size-full object-cover" :src="mediaUrl" :srcset="adData.media_srcset || undefined"
                    sizes="(max-width: 640px) 100vw, 640px" :alt="adData.headline || adData.title" @load="readImage">
            </div>
        </slot>
        <p v-if="adData.product?.price" class="px-4 py-2 text-sm font-semibold">{{ adData.product.price }}</p>
        <AdFeedAttachment v-bind:adData="adData" :preview="preview" @activate="$emit('activate', $event)" />
        <div v-if="preview" class="flex items-center gap-5 px-4 py-3 text-sm text-lab-sc" aria-label="Preview actions">
            <button type="button" disabled class="inline-flex cursor-default items-center gap-1.5 opacity-70" :aria-label="labels.like || 'Like'">
                <SvgIcon name="heart-rounded" type="line" classes="size-5" />
            </button>
            <button type="button" disabled class="inline-flex cursor-default items-center gap-1.5 opacity-70" :aria-label="labels.comment || 'Comment'">
                <SvgIcon name="message-circle-02" type="line" classes="size-5" />
            </button>
            <button type="button" disabled class="inline-flex cursor-default items-center gap-1.5 opacity-70" :aria-label="labels.share || 'Share'">
                <SvgIcon name="share-06" type="line" classes="size-5" />
            </button>
            <button type="button" disabled class="ml-auto cursor-default opacity-70" :aria-label="labels.save || 'Save'">
                <SvgIcon name="bookmark" type="line" classes="size-5" />
            </button>
        </div>
        <div v-else class="flex items-center gap-5 px-4 py-3 text-sm text-lab-sc">
            <button type="button" v-on:click="engage('like')" v-bind:class="{ 'text-brand-900': viewer.liked }" class="inline-flex items-center gap-1.5"><SvgIcon name="heart-rounded" type="line" classes="size-5"></SvgIcon><span>{{ counts.likes || 0 }}</span></button>
            <button type="button" v-on:click="commentsOpen = true" class="inline-flex items-center gap-1.5"><SvgIcon name="message-circle-02" type="line" classes="size-5"></SvgIcon><span>{{ counts.comments || 0 }}</span></button>
            <button type="button" v-on:click="shareAd" class="inline-flex items-center gap-1.5"><SvgIcon name="share-06" type="line" classes="size-5"></SvgIcon><span>{{ counts.shares || 0 }}</span></button>
            <button type="button" v-on:click="engage('save')" v-bind:class="{ 'text-brand-900': viewer.saved }" class="ml-auto"><SvgIcon name="bookmark" type="line" classes="size-5"></SvgIcon></button>
        </div>
        <AdCommentsDialog v-if="commentsOpen" v-bind:adData="adData" placement="feed" v-on:close="commentsOpen = false" v-on:updated="updateCounts"></AdCommentsDialog>
    </article>
</template>

<script setup>
import { computed, ref } from 'vue';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
import { shareSponsoredAd } from '@/kernel/services/ads/sponsored-social.js';
import { campaignFeedImageStyle } from '@/kernel/services/media/ad-presentation.js';
import SvgIcon from '@/kernel/vue/components/icons/SvgIcon.vue';
import AdDisclosureMenu from './AdDisclosureMenu.vue';
import AdFeedAttachment from './AdFeedAttachment.vue';
import AdCommentsDialog from './AdCommentsDialog.vue';
import AdImageViewer from './AdImageViewer.vue';
import AdCreativeMedia from './AdCreativeMedia.vue';
import AdFeedVideo from './AdFeedVideo.vue';
import VerificationBadge from '@/kernel/vue/components/general/badges/VerificationBadge.vue';

const props = defineProps({
    adData: { type: Object, required: true },
    preview: Boolean,
    labels: { type: Object, default: () => ({}) },
});
defineEmits(['hide', 'activate']);
const advertiser = computed(() => props.adData.advertiser || {});
const author = computed(() => props.preview && props.adData.source_type === 'post'
    ? (props.adData.post_author || props.adData.source_post?.relations?.user || advertiser.value)
    : advertiser.value);
const caption = computed(() => props.adData.primary_text || props.adData.content || '');
const mediaUrl = computed(() => props.adData.media_url || props.adData.preview_image_url);
const poster = computed(() => props.adData.thumbnail_url || props.adData.preview_image_url);
const counts = ref({ ...props.adData.engagement_counts });
const viewer = ref({ ...props.adData.viewer_engagement });
const expanded = ref(false);
const commentsOpen = ref(false);
const dimensions = ref(null);
const imageFrameStyle = computed(() => campaignFeedImageStyle(
    { metadata: props.adData.media_metadata }, dimensions.value?.url === mediaUrl.value ? dimensions.value : null,
));
function readImage({ target }) {
    dimensions.value = { url: mediaUrl.value, width: target.naturalWidth, height: target.naturalHeight };
}

const updateCounts = (next) => { counts.value = { ...counts.value, ...next }; };
const pendingEngagements = new Set();
const engage = async (type) => {
    if (props.preview || pendingEngagements.has(type)) return;
    const field = type === 'like' ? 'liked' : 'saved';
    const total = type === 'like' ? 'likes' : 'saves';
    const previous = Boolean(viewer.value[field]);
    const oldCount = Number(counts.value[total] || 0);
    pendingEngagements.add(type);
    viewer.value[field] = !previous;
    counts.value[total] = Math.max(0, oldCount + (previous ? -1 : 1));
    try {
        const response = await colibriAPI().ads().params({ placement: 'feed' }).with({
            type, active: !previous, delivery_id: props.adData.delivery_id
        }).sendTo('engage/' + props.adData.id);
        updateCounts(response.data.data.counts || {});
        viewer.value[field] = response.data.data.active;
    } catch (_) {
        viewer.value[field] = previous;
        counts.value[total] = oldCount;
    } finally {
        pendingEngagements.delete(type);
    }
};
const shareAd = async () => {
    if (await shareSponsoredAd(props.adData, 'feed')) {
        counts.value.shares = Number(counts.value.shares || 0) + 1;
    }
};
</script>
