<template>
    <p class="ad-field-label" :id="placementLabel">{{ labels.placement }}</p>
    <p v-if="data.upload_status" role="status" class="ad-help">{{ labels[data.upload_status] }}</p>
    <div v-if="available.length" class="ad-preview-placements" role="tablist" :aria-labelledby="placementLabel" @keydown="moveTabFocus">
        <button v-for="item in available" :key="item" type="button" role="tab"
            :id="tabId(item)" :aria-controls="panelId(item)" :aria-selected="placement === item" :tabindex="placement === item ? 0 : -1"
            class="ad-button ad-preview-placement" @click="select(item)">
            <template v-if="item === 'sidebar'">
                <span class="ad-preview-desktop-label">{{ labels.sidebar }}</span>
                <span class="ad-preview-mobile-label">{{ labels.mobile_explore }}</span>
            </template>
            <template v-else>{{ labels[item] }}</template>
        </button>
    </div>
    <p v-else role="status" class="ad-help">{{ labels.no_placement }}</p>
    <div v-for="item in available" :key="item" role="tabpanel" :id="panelId(item)" :aria-labelledby="tabId(item)" :hidden="placement !== item" :tabindex="placement === item ? 0 : -1">
        <template v-if="item === placement">
            <div v-if="item === 'reels' || item === 'stories'" class="ad-reel-preview-tools">
                <button type="button" class="ad-button" :aria-pressed="safeZone" @click="safeZone = !safeZone">{{ labels.safe_zone }}</button>
                <p v-if="safeZone" class="ad-help">{{ labels.safe_zone_help }}</p>
            </div>
            <div class="ad-preview-card" :class="'is-' + item">
                <AdFeedCreative v-if="item === 'feed'" :ad-data="data" preview :labels="labels" @activate="openDestination">
                    <template #media>
                        <AdCreativeMedia v-if="data.creative_items?.length" :items="data.creative_items" :alt="data.headline" :labels="labels">
                            <template #images="{ items }">
                                <AdImageViewer :items="items" :alt="data.headline" :title="labels.gallery" post-layout
                                    :open-label="labels.open_image" :previous-label="labels.previous_image"
                                    :next-label="labels.next_image" :close-label="labels.close" />
                            </template>
                            <template #video="{ item }">
                                <AdPreviewVideo :key="item.source_url" ref="players" :source="item.source_url"
                                    :poster="item.thumbnail_url" :metadata="item.metadata" :labels="labels" />
                            </template>
                        </AdCreativeMedia>
                        <AdImageViewer v-else-if="images.length" :items="images" :alt="data.headline" :title="labels.gallery" post-layout
                            :open-label="labels.open_image" :previous-label="labels.previous_image" :next-label="labels.next_image" :close-label="labels.close" />
                        <AdPreviewVideo v-else-if="data.media_type === 'video' && data.media_url" :key="data.media_url" ref="players"
                            :source="data.media_url" :poster="data.thumbnail_url" :metadata="data.media_metadata" :labels="labels" />
                        <p v-else-if="!data.primary_text" class="ad-help p-4">{{ labels.empty_preview }}</p>
                    </template>
                </AdFeedCreative>
                <div v-else-if="item === 'reels'" class="ad-reel-preview-frame" :class="{ 'has-safe-zone': safeZone }">
                    <AdMediaSequence :items="reelsItems" :alt="data.headline" :active="!destinationOpen"
                        :labels="labels" :presentation="data.media_presentation" :presentation-asset-id="reelsItems[0]?.id" reel preview />
                    <div class="ad-reel-preview-rail" aria-hidden="true">
                        <SvgIcon v-for="icon in ['heart-rounded', 'message-circle-02', 'share-06']" :key="icon" :name="icon" type="line" classes="size-6" />
                    </div>
                    <AdReelOverlay :ad-data="data" :labels="labels" preview @activate="openDestination" />
                </div>
                <div v-else-if="item === 'stories'" class="ad-reel-preview-frame" :class="{ 'has-safe-zone': safeZone }">
                    <AdPreviewVideo v-if="data.media_type === 'video' && data.media_url" :key="data.media_url"
                        ref="players" :source="data.media_url" :poster="data.thumbnail_url" :metadata="data.media_metadata" :labels="labels" reel />
                    <img v-else-if="data.media_url" :src="data.media_url" :alt="data.headline" class="size-full object-cover" decoding="async">
                    <p v-else class="ad-reel-preview-placeholder">{{ labels.empty_preview }}</p>
                    <AdReelOverlay :ad-data="data" :labels="labels" preview @activate="openDestination" />
                </div>
                <div v-else-if="item === 'marketplace_detail'" class="overflow-hidden rounded-xl border border-bord-pr bg-bg-pr">
                    <div class="flex items-center gap-2 p-3">
                        <img v-if="data.advertiser?.avatar_url" :src="data.advertiser.avatar_url" alt="" class="size-9 rounded-full object-cover">
                        <span class="min-w-0 flex-1">
                            <strong class="block truncate text-sm">{{ data.advertiser?.name || 'Advertiser' }}</strong>
                            <small class="text-lab-sc">{{ labels.ad }} · {{ labels.sponsored }}</small>
                        </span>
                    </div>
                    <AdMediaSequence v-if="sidebarItems.length" :items="sidebarItems" :alt="data.headline" :active="!destinationOpen" preview />
                    <img v-else-if="data.media_url" :src="data.media_url" :alt="data.headline" class="aspect-square w-full object-contain bg-fill-qt">
                    <h3 class="p-3 text-sm font-semibold text-lab-pr2 line-clamp-2">{{ data.headline }}</h3>
                </div>
                <AdCompactCreative v-else :ad-data="data" :desktop="desktop" :ad-label="labels[item] || labels.ad" preview @activate="openDestination">
                    <template #media>
                        <AdMediaSequence v-if="item === 'sidebar' && sidebarItems.length" :items="sidebarItems"
                            :alt="data.headline" :active="!destinationOpen" :labels="labels" preview />
                        <img v-else-if="compactImage" :src="compactImage" :alt="data.headline" class="w-full" decoding="async">
                        <div v-else class="ad-compact-placeholder"></div>
                    </template>
                </AdCompactCreative>
            </div>
        </template>
    </div>
    <p class="ad-help">{{ labels.only }}</p>
    <dialog ref="dialog" class="ad-preview-dialog" :aria-label="data.native_message ? labels.messenger : labels.destination" @close="restoreFocus">
        <div class="ad-preview-dialog-heading">
            <h3>{{ data.native_message ? labels.messenger : labels.destination }}</h3>
            <button type="button" class="ad-button" autofocus @click="dialog.close()">{{ labels.close }}</button>
        </div>
        <AdMessageCard v-if="data.native_message" :card="messageCard" preview />
        <p v-else class="ad-help break-all">{{ data.target_url }}</p>
    </dialog>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref, useId, watch } from 'vue';
import AdFeedCreative from '@/kernel/vue/components/ads/AdFeedCreative.vue';
import AdCompactCreative from '@/kernel/vue/components/ads/AdCompactCreative.vue';
import AdReelOverlay from '@/kernel/vue/components/ads/AdReelOverlay.vue';
import AdMessageCard from '@/kernel/vue/components/ads/AdMessageCard.vue';
import AdImageViewer from '@/kernel/vue/components/ads/AdImageViewer.vue';
import AdCreativeMedia from '@/kernel/vue/components/ads/AdCreativeMedia.vue';
import AdMediaSequence from '@/kernel/vue/components/ads/AdMediaSequence.vue';
import SvgIcon from '@/kernel/vue/components/icons/SvgIcon.vue';
import AdPreviewVideo from './AdPreviewVideo.vue';

const props = defineProps({
    data: { type: Object, required: true },
    labels: { type: Object, required: true },
    initialPlacement: String,
    onPlacement: { type: Function, required: true },
});

const id = useId();
const placementLabel = `${id}-placement`;
const tabId = item => `${id}-${item}-tab`;
const panelId = item => `${id}-${item}-panel`;
const available = computed(() => ['feed', 'reels', 'sidebar', 'stories', 'marketplace', 'marketplace_detail', 'jobs'].filter(item => props.data.placements.includes(item)));
const placement = ref(available.value.includes(props.initialPlacement) ? props.initialPlacement : available.value[0]);
const safeZone = ref(false);
const dialog = ref(null);
const destinationOpen = ref(false);
const players = ref([]);
const deviceQuery = window.matchMedia('(min-width: 1024px)');
const desktop = ref(deviceQuery.matches);
let opener;

const reelsItems = computed(() => props.data.reels_items?.length ? props.data.reels_items : props.data.reels_media_url
    ? [{
        id: props.data.reels_framing_key || 'preview-reel', type: props.data.reels_media_type, source_url: props.data.reels_media_url,
        thumbnail_url: props.data.reels_thumbnail_url, metadata: props.data.reels_metadata,
    }] : []);
const sidebarItems = computed(() => props.data.sidebar_items?.length ? props.data.sidebar_items : props.data.media_url
    ? [{
        id: 'preview-sidebar', type: props.data.media_type, source_url: props.data.media_url,
        thumbnail_url: props.data.thumbnail_url, metadata: props.data.media_metadata,
    }] : []);
const compactImage = computed(() => props.data.compact_media_url
    || (props.data.media_type === 'video' ? props.data.thumbnail_url : props.data.media_url));
const images = computed(() => {
    if (props.data.media_items?.length) return props.data.media_items.filter(item => item.source_url);
    if (['image', 'gif'].includes(props.data.media_type) && props.data.media_url) {
        return [{ source_url: props.data.media_url, metadata: props.data.media_metadata }];
    }
    return [];
});
const messageCard = computed(() => ({
    title: props.data.headline,
    description: props.data.primary_text,
    thumbnail_url: props.data.thumbnail_url || images.value[0]?.source_url,
    greeting: props.data.message_greeting,
    source: props.data.message_card_source,
}));

function select(item) {
    if (item === placement.value) return;
    placement.value = item;
    safeZone.value = false;
    props.onPlacement(item);
}

function moveTabFocus(event) {
    const tabs = [...event.currentTarget.querySelectorAll('[role="tab"]')];
    const index = tabs.indexOf(event.target);
    const next = {
        ArrowLeft: (index + tabs.length - 1) % tabs.length,
        ArrowRight: (index + 1) % tabs.length,
        Home: 0,
        End: tabs.length - 1,
    }[event.key];
    if (index === -1 || next === undefined) return;
    event.preventDefault();
    tabs[next]?.focus();
}

function openDestination(event) {
    players.value.forEach(player => player.pause());
    opener = event.currentTarget;
    destinationOpen.value = true;
    dialog.value.showModal();
}

function restoreFocus() {
    destinationOpen.value = false;
    if (opener?.isConnected) opener.focus();
}

function updateDevice(event) {
    desktop.value = event.matches;
}

watch(available, items => {
    if (!items.includes(placement.value)) select(items[0]);
});
onMounted(() => {
    if (placement.value) props.onPlacement(placement.value);
    deviceQuery.addEventListener('change', updateDevice);
});
onBeforeUnmount(() => deviceQuery.removeEventListener('change', updateDevice));
</script>
