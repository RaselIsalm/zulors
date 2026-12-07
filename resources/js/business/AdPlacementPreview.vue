<template>
    <p class="ad-field-label" :id="labelId">{{ labels.placement }}</p>
    <div class="ad-preview-placements" role="tablist" :aria-labelledby="labelId">
        <button v-for="(label, key) in placements" :key="key" type="button"
            class="ad-button ad-preview-placement" role="tab" :id="tabId(key)"
            :aria-selected="placement === key" :aria-controls="panelId(key)" :tabindex="placement === key ? 0 : -1"
            @click="selectPlacement(key)" @keydown="moveTabFocus"
            @keyup.enter="selectPlacement(key)" @keyup.space="selectPlacement(key)">{{ key === 'sidebar' && mobile ? labels.mobileExplore : label }}</button>
    </div>

    <div v-for="(_, key) in placements" :key="key" role="tabpanel" :id="panelId(key)"
        :aria-labelledby="tabId(key)" :hidden="key !== placement">
    <article v-if="key === placement" class="ad-preview-card" :data-placement="placement" :aria-label="labels.title">
        <AdFeedCreative v-if="placement === 'feed'" :ad-data="ad" preview :media-error-label="labels.error"
            @open-images="openGallery" @preview-message="openMessenger">
            <template v-if="ad.video_url" #media>
                <AdPreviewVideo :key="ad.video_url" ref="player" class="ad-preview-media" :source="ad.video_url"
                    :poster="ad.thumbnail_url" :metadata="ad.media_metadata" :labels="labels" />
            </template>
        </AdFeedCreative>

        <template v-else-if="placement === 'reels'">
            <button type="button" class="ad-button ad-reel-safe-toggle" :aria-pressed="safeZone" @click="safeZone = !safeZone">{{ labels.safeZone }}</button>
            <p v-if="safeZone" class="ad-help px-3">{{ labels.safeZoneHelp }}</p>
            <div class="ad-preview-media ad-preview-reel" :class="{ 'has-video': videoUrl, 'has-safe-zone': safeZone }">
                <img v-if="ad.reels_thumbnail_url && !ad.media_presentation?.reels?.approved"
                    class="pointer-events-none absolute inset-0 size-full scale-110 object-cover opacity-35 blur-2xl"
                    :src="ad.reels_thumbnail_url" alt="">
                <AdPreviewVideo v-if="videoUrl" :key="videoUrl" ref="player" :source="videoUrl" :poster="ad.reels_thumbnail_url"
                    :metadata="ad.reels_metadata" :crop="cropStyle" :labels="labels" reel />
                <img v-else-if="ad.reels_media_url" class="absolute inset-0 size-full object-contain"
                    :style="cropStyle" :src="ad.reels_media_url" :alt="ad.headline" @error="mediaFailed = true">
                <AdReelOverlay :ad-data="ad" :labels="labels" preview @preview-message="openMessenger" />
            </div>
            <p v-if="mediaFailed || (!videoUrl && !ad.reels_media_url)" class="ad-preview-media-error" role="status">{{ labels.error }}</p>
        </template>

        <AdSidebarCreative v-else :title="mobile ? ad.headline || ad.title : ad.title"
            :caption="ad.primary_text" :ad-label="labels.ad" :mobile="mobile">
            <template #media>
                <div class="ad-preview-media">
                    <div v-if="ad.media_images.length > 1" class="ad-photo-gallery cursor-pointer">
                        <PostContentImageLayout :post-media="ad.media_images" is-selectable
                            @select="index => openGallery(ad.media_images.map(image => image.source_url), index)" />
                    </div>
                    <AdPreviewVideo v-else-if="ad.video_url" :key="ad.video_url" ref="player" :source="ad.video_url"
                        :poster="ad.thumbnail_url" :metadata="ad.media_metadata" :labels="labels" />
                    <img v-else-if="ad.media_url" :src="ad.media_url" :alt="ad.headline" @error="mediaFailed = true">
                </div>
                <p v-if="mediaFailed" class="ad-preview-media-error" role="status">{{ labels.error }}</p>
            </template>
            <button v-if="ad.native_message" type="button" class="ad-sidebar-preview-cta" @click="openMessenger">{{ ad.cta_text }}</button>
            <span v-else-if="ad.cta_enabled" class="ad-sidebar-preview-cta">{{ ad.cta_text }}</span>
        </AdSidebarCreative>
    </article>
    </div>

    <p class="ad-help">{{ labels.safe }}</p>

    <dialog ref="dialog" class="ad-preview-dialog" :aria-label="showMessenger ? labels.messenger : labels.photos"
        @close="closeDialog" @keydown.left="changePhoto(-1)" @keydown.right="changePhoto(1)">
        <div class="ad-preview-dialog-header">
            <h3>{{ showMessenger ? labels.messenger : labels.photos }}</h3>
            <button type="button" class="ad-button" autofocus :aria-label="labels.close" @click="dialog.close()">×</button>
        </div>
        <template v-if="showMessenger">
            <p v-if="ad.message_greeting" class="whitespace-pre-wrap break-words">{{ ad.message_greeting }}</p>
            <div class="flex items-start gap-3">
                <img v-if="chatThumbnail" :src="chatThumbnail" alt="" class="size-16 shrink-0 rounded-lg object-cover">
                <div class="min-w-0 break-words">
                    <strong>{{ ad.headline }}</strong>
                    <p class="line-clamp-3">{{ ad.primary_text }}</p>
                    <span class="text-lab-sc">{{ ad.message_card_source === 'post' ? labels.viewPost : labels.viewAd }}</span>
                </div>
            </div>
        </template>
        <template v-else-if="photos.length">
            <img class="ad-preview-dialog-photo" :src="photos[photoIndex]" :alt="`${labels.photos} ${photoIndex + 1}`">
            <div class="ad-preview-dialog-controls">
                <button type="button" class="ad-button" :aria-label="labels.previous" @click="changePhoto(-1)">‹</button>
                <span aria-live="polite">{{ photoIndex + 1 }} / {{ photos.length }}</span>
                <button type="button" class="ad-button" :aria-label="labels.next" @click="changePhoto(1)">›</button>
            </div>
        </template>
    </dialog>
</template>

<script setup>
import { computed, onMounted, onUnmounted, ref, useId } from 'vue';
import AdPreviewVideo from './AdPreviewVideo.vue';
import AdFeedCreative from '@/kernel/vue/components/ads/AdFeedCreative.vue';
import AdReelOverlay from '@/kernel/vue/components/ads/AdReelOverlay.vue';
import AdSidebarCreative from '@/kernel/vue/components/ads/AdSidebarCreative.vue';
import PostContentImageLayout from '@/kernel/vue/components/media/image/PostContentImageLayout.vue';
import { reelsCropStyle } from '@/kernel/services/media/ad-presentation.js';

const props = defineProps({
    ad: { type: Object, required: true },
    placements: { type: Object, required: true },
    labels: { type: Object, required: true },
    initialPlacement: String,
    remember: { type: Function, required: true },
});
const keys = Object.keys(props.placements);
const placement = ref(keys.includes(props.initialPlacement) ? props.initialPlacement : (props.placements.feed ? 'feed' : keys[0]));
const id = useId();
const labelId = `${id}-placements`;
const tabId = key => `${id}-${key}-tab`;
const panelId = key => `${id}-${key}-panel`;
const player = ref([]);
const safeZone = ref(false);
let opener;
const mediaFailed = ref(false);
const mobileQuery = window.matchMedia('(max-width: 1023px)');
const mobile = ref(mobileQuery.matches);
const dialog = ref(null);
const showMessenger = ref(false);
const photos = ref([]);
const photoIndex = ref(0);
const videoUrl = computed(() => props.ad.reels_media_type === 'video' ? props.ad.reels_media_url : null);
const cropStyle = computed(() => reelsCropStyle(props.ad.media_presentation));
const chatThumbnail = computed(() => props.ad.thumbnail_url || (props.ad.media_type === 'image' ? props.ad.media_url : null));

function selectPlacement(key) {
    if (key === placement.value) return;
    pauseVideo();
    mediaFailed.value = false;
    safeZone.value = false;
    placement.value = key;
    props.remember(key);
}

function moveTabFocus(event) {
    const tabs = [...event.currentTarget.parentElement.querySelectorAll('[role="tab"]')];
    const current = tabs.indexOf(event.currentTarget);
    if (current < 0) return;

    const next = {
        ArrowLeft: (current + tabs.length - 1) % tabs.length,
        ArrowRight: (current + 1) % tabs.length,
        Home: 0,
        End: tabs.length - 1,
    }[event.key];
    if (next === undefined) return;
    event.preventDefault();
    tabs[next]?.focus();
}

function pauseVideo() {
    player.value.forEach(video => video.pause());
}

function updateDevice() {
    mobile.value = mobileQuery.matches;
}

function openMessenger() {
    pauseVideo();
    opener = document.activeElement;
    showMessenger.value = true;
    dialog.value.showModal();
}

function openGallery(images, index = 0) {
    opener = document.activeElement;
    photos.value = images;
    photoIndex.value = index;
    dialog.value.showModal();
}

function changePhoto(delta) {
    if (!photos.value.length) return;
    photoIndex.value = (photoIndex.value + delta + photos.value.length) % photos.value.length;
}

function closeDialog() {
    showMessenger.value = false;
    photos.value = [];
    if (opener?.isConnected) opener.focus();
}

onMounted(() => {
    props.remember(placement.value);
    mobileQuery.addEventListener('change', updateDevice);
});
onUnmounted(() => mobileQuery.removeEventListener('change', updateDevice));
</script>
