<template>
    <article v-show="!adData.engagement_post?.meta?.engagement_unavailable" ref="root" :data-campaign-id="adData.id" data-campaign-placement="marketplace_detail" class="relative min-w-0 rounded-xl border border-bord-pr bg-bg-pr">
        <header class="flex min-w-0 items-center gap-2 p-3">
            <RouterLink v-if="advertiser.username" :to="{ name: 'profile_index', params: { id: advertiser.username } }"
                class="flex min-w-0 flex-1 items-center gap-2">
                <img :src="advertiser.avatar_url" :alt="advertiser.name || ''" class="size-9 shrink-0 rounded-full border border-bord-pr object-cover" loading="lazy">
                <span class="min-w-0">
                    <strong class="block truncate text-par-s font-semibold text-lab-pr2">{{ advertiser.name }}</strong>
                    <small class="block text-cap-l text-lab-sc">{{ $t('labels.ad') }} · {{ $t('labels.sponsored') }}</small>
                </span>
            </RouterLink>
            <div v-else class="flex min-w-0 flex-1 items-center gap-2">
                <img :src="advertiser.avatar_url" alt="" class="size-9 shrink-0 rounded-full border border-bord-pr object-cover" loading="lazy">
                <span class="min-w-0">
                    <strong class="block truncate text-par-s font-semibold text-lab-pr2">{{ advertiser.name }}</strong>
                    <small class="block text-cap-l text-lab-sc">{{ $t('labels.ad') }} · {{ $t('labels.sponsored') }}</small>
                </span>
            </div>
            <AdDisclosureMenu :ad-data="adData" placement="marketplace_detail" @hide="$emit('hide', adData.id)" />
        </header>

        <div v-if="isVideo" class="max-h-[22rem] overflow-hidden bg-fill-qt [&_video]:mx-auto [&_video]:max-h-[22rem] [&_video]:object-contain">
            <AdMediaSequence :key="adData.delivery_id" :items="mediaItems" :alt="adData.headline || adData.title" />
        </div>
        <a v-else-if="adData.click_url && imageUrl" :href="adData.click_url" :target="opensNewWindow ? '_blank' : undefined"
            :rel="opensNewWindow ? 'noopener' : undefined" class="block aspect-square overflow-hidden bg-fill-qt">
            <img :data-ad-creative-id="image?.id || adData.creative_asset_id" :src="imageUrl" :srcset="image?.srcset || undefined" :alt="adData.headline || adData.title"
                class="size-full object-contain" loading="lazy" decoding="async">
        </a>

        <AdFeedAttachment v-if="adData.cta_enabled && adData.click_url" :ad-data="adData" />
        <div v-else class="p-3">
            <a v-if="adData.click_url" :href="adData.click_url" :target="opensNewWindow ? '_blank' : undefined"
                :rel="opensNewWindow ? 'noopener' : undefined"
                class="block break-words text-par-s font-semibold leading-5 text-lab-pr2 hover:underline line-clamp-2">
                {{ adData.headline || adData.title }}
            </a>
            <h3 v-else class="break-words text-par-s font-semibold leading-5 text-lab-pr2 line-clamp-2">
                {{ adData.headline || adData.title }}
            </h3>
        </div>
        <AdPostActions :ad-data="adData" :desktop="desktop" />
    </article>
</template>

<script setup>
import AdFeedAttachment from './AdFeedAttachment.vue';
import AdPostActions from './AdPostActions.vue';
import { computed, ref } from 'vue';
import { useAdViewability } from '@/kernel/services/media/ad-viewability.js';
import AdDisclosureMenu from './AdDisclosureMenu.vue';
import AdMediaSequence from './AdMediaSequence.vue';

const props = defineProps({ adData: { type: Object, required: true }, desktop: Boolean });
defineEmits(['hide']);
const root = ref(null);
const advertiser = computed(() => props.adData.advertiser || {});
const mediaItems = computed(() => {
    if (props.adData.creative_items?.length) return props.adData.creative_items;
    const { media_type: type, media_url, video_url, thumbnail_url, media_metadata, creative_asset_id: id } = props.adData;
    const source_url = type === 'video' ? video_url : media_url;
    return source_url ? [{ id, type, source_url, thumbnail_url, metadata: media_metadata }] : [];
});
const isVideo = computed(() => props.adData.media_type === 'video' || props.adData.placement_creative?.media_type === 'video');
const image = computed(() => mediaItems.value.find(item => item.type !== 'video') || mediaItems.value[0]);
const imageUrl = computed(() => image.value?.source_url || props.adData.media_url || props.adData.preview_image_url);
const opensNewWindow = computed(() => props.adData.destination_type !== 'zulors_message');

useAdViewability(root, () => props.adData, 'marketplace_detail');
</script>
