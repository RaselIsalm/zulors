<template>
    <div ref="root" :class="reel ? 'absolute inset-0' : 'relative'" data-ad-media-sequence>
        <img v-if="item?.type === 'video' && item.thumbnail_url && !hasVisualFrame"
            class="pointer-events-none absolute inset-0 z-10 size-full object-contain"
            :src="item.thumbnail_url" alt="" aria-hidden="true">
        <video v-if="item?.type === 'video'" :key="item.source_url" ref="video"
            :class="[reel ? 'absolute inset-0 size-full object-contain' : 'block h-auto w-full',
                { 'opacity-0': item.thumbnail_url && !hasVisualFrame }]"
            :style="reel ? cropStyle : compactVideoStyle" :data-ad-creative-id="item.id"
            :data-ad-awaiting-frame="item.thumbnail_url && !hasVisualFrame"
            :poster="item.thumbnail_url || undefined" :aria-label="labels.video || alt"
            :controls="!reel && requested" :loop="reel && items.length === 1" :muted="muted"
            preload="none" playsinline @click.stop="reel && togglePlayback()" @canplay="syncVideo"
            @loadeddata="revealFrame" @playing="onPlaying" @pause="playing = false" @waiting="playing = false"
            @timeupdate="$emit('timeupdate', $event)" @ended="onEnded" @error="onVideoError"></video>
        <img v-else-if="item" :key="item.source_url" :src="item.source_url" :alt="alt"
            :class="reel ? 'absolute inset-0 size-full object-contain' : 'block h-auto w-full'"
            :srcset="item.srcset || undefined" :sizes="reel ? '100vw' : '(max-width: 640px) 100vw, 350px'"
            :data-ad-creative-id="item.id" decoding="async" @load="imageReady = true" @error="skipFailed">
        <p v-else class="grid h-full place-items-center p-4 text-center text-sm" role="status">
            {{ failed.size ? (labels.error || 'This media is unavailable.') : (labels.empty_preview || 'No media available.') }}
        </p>

        <button v-if="item?.type === 'video' && (reel || !requested)" type="button"
            class="absolute right-2 z-30 grid size-9 place-items-center rounded-full bg-black/75 text-white"
            style="top:var(--ad-media-controls-top,.5rem)"
            :aria-label="playing ? (labels.pause || 'Pause video') : (labels.play || 'Play video')"
            @click.stop="togglePlayback">
            <SvgIcon :name="playing ? 'pause' : 'play'" type="solid" classes="size-4" aria-hidden="true" />
        </button>
        <button v-if="reel && item?.type === 'video'" type="button"
            class="absolute right-2 z-30 grid size-9 place-items-center rounded-full bg-black/75 text-white"
            style="top:calc(var(--ad-media-controls-top,.5rem) + 2.5rem)"
            :aria-label="muted ? (labels.unmute || 'Unmute') : (labels.mute || 'Mute')" @click.stop="muted = !muted">
            <SvgIcon :name="muted ? 'volume-x' : 'volume-max'" type="line" classes="size-4" aria-hidden="true" />
        </button>
        <div v-if="items.length > 1"
            :class="reel ? 'absolute left-2 z-30' : 'flex justify-center py-2'"
            style="top:var(--ad-media-controls-top,.5rem)"
            role="group" :aria-label="labels.media_selection || 'Creative media'">
            <div class="flex items-center gap-2 rounded-full bg-black/75 px-1 text-xs text-white">
                <button type="button" class="grid size-9 place-items-center rounded-full" :aria-label="labels.previous_media || 'Previous media'"
                    @click.stop="move(-1)">‹</button>
                <span>{{ index + 1 }} / {{ items.length }}</span>
                <button type="button" class="grid size-9 place-items-center rounded-full" :aria-label="labels.next_media || 'Next media'"
                    @click.stop="move(1)">›</button>
            </div>
        </div>
    </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { colibriEventBus } from '@/kernel/events/bus/index.js';
import { buildAdaptiveVideoSource } from '@/kernel/services/media/adaptive-video/index.js';
import { createAdaptiveVideoPlaybackController } from '@/kernel/services/media/adaptive-video/playback.js';
import { campaignFeedVideoStyle, reelsCropStyle } from '@/kernel/services/media/ad-presentation.js';
import { revealAfterDecodedFrame } from '@/kernel/services/media/visual-frame.js';
import SvgIcon from '@/kernel/vue/components/icons/SvgIcon.vue';

const props = defineProps({
    items: { type: Array, required: true },
    active: { type: Boolean, default: true },
    reel: Boolean,
    preview: Boolean,
    alt: { type: String, default: '' },
    labels: { type: Object, default: () => ({}) },
    presentation: Object,
    presentationAssetId: [String, Number],
});
const emit = defineEmits(['playing', 'timeupdate', 'ended']);
const root = ref(null);
const video = ref(null);
const index = ref(0);
const failed = ref(new Set());
const visible = ref(false);
const foreground = ref(!document.hidden);
const imageReady = ref(false);
const requested = ref(false);
const paused = ref(false);
const muted = ref(true);
const playing = ref(false);
const hasVisualFrame = ref(false);
const dimensions = ref(null);
const item = computed(() => {
    const selected = props.items[index.value];
    return selected?.source_url && !failed.value.has(selected.source_url) ? selected : null;
});
const enabled = computed(() => props.active && visible.value && foreground.value);
const shouldPlay = computed(() => enabled.value && !paused.value && (props.reel || requested.value));
const cropStyle = computed(() => item.value?.type === 'video' && props.presentationAssetId != null
    && String(item.value.id) === String(props.presentationAssetId) ? reelsCropStyle(props.presentation) : null);
const compactVideoStyle = computed(() => campaignFeedVideoStyle(item.value?.metadata, dimensions.value));

let observer;
let playback;
let attachedVideo;
let pendingPlay;
let cancelFrameReveal = () => {};

function move(direction) {
    for (let step = 1; step <= props.items.length; step++) {
        const next = (index.value + direction * step + props.items.length) % props.items.length;
        const candidate = props.items[next];
        if (candidate.source_url && !failed.value.has(candidate.source_url)) {
            index.value = next;
            return;
        }
    }
}

function skipFailed() {
    if (!item.value) return;
    failed.value.add(item.value.source_url);
    move(1);
}

function syncVideo() {
    const player = video.value;
    if (!player || !item.value) return;
    if (player.videoWidth && player.videoHeight) dimensions.value = { width: player.videoWidth, height: player.videoHeight };
    if (!shouldPlay.value) {
        player.pause();
        return;
    }
    if (attachedVideo !== player) {
        playback?.destroy();
        playback = createAdaptiveVideoPlaybackController(player, { onFatalError: skipFailed });
        attachedVideo = player;
        if (!playback.attach(buildAdaptiveVideoSource({ source_url: item.value.source_url }))) {
            skipFailed();
            return;
        }
    }
    if (player.paused && player.src && pendingPlay !== player) {
        pendingPlay = player;
        player.play().catch(error => {
            if (error.name !== 'AbortError' && player === video.value && shouldPlay.value) {
                paused.value = true;
                if (!props.reel) requested.value = false;
            }
        }).finally(() => { if (pendingPlay === player) pendingPlay = null; });
    }
}

function togglePlayback() {
    if (!video.value) return;
    if (playing.value) {
        paused.value = true;
        video.value.pause();
    } else {
        requested.value = true;
        paused.value = false;
        syncVideo();
    }
}

function onPlaying(event) {
    if (!enabled.value) {
        event.target.pause();
        return;
    }
    playing.value = true;
    revealFrame();
    if (!props.preview) colibriEventBus.emit('media:pause-all', event.target);
    emit('playing', event);
}

function revealFrame() {
    if (hasVisualFrame.value) return;
    cancelFrameReveal();
    cancelFrameReveal = revealAfterDecodedFrame(video.value, () => { hasVisualFrame.value = true; });
}

function onEnded(event) {
    emit('ended', event);
    if (props.reel && enabled.value && props.items.length > 1) move(1);
}

function onVideoError(event) {
    if (event.target === attachedVideo && event.target.error) skipFailed();
}

function updateVisibility() {
    foreground.value = !document.hidden;
}

function pauseForOtherVideo(player) {
    if (video.value && player !== video.value && !video.value.paused) {
        paused.value = true;
        video.value.pause();
    }
}

watch(() => props.items.map(asset => asset.source_url).join('\0'), () => {
    index.value = 0;
    failed.value.clear();
});
watch([index, () => item.value?.source_url], () => {
    imageReady.value = false;
    requested.value = false;
    paused.value = false;
    playing.value = false;
    hasVisualFrame.value = false;
    cancelFrameReveal();
    dimensions.value = null;
    const previousPlayback = playback;
    playback = null;
    attachedVideo = null;
    previousPlayback?.destroy();
});
watch([video, shouldPlay], syncVideo, { flush: 'post' });
watch(() => props.active, value => { if (value) paused.value = false; });
watch([enabled, item, imageReady], ([active, asset, loaded], _, cleanup) => {
    if (!props.reel || !active || !loaded || !asset || asset.type === 'video' || props.items.length < 2) return;
    const timer = window.setTimeout(() => move(1), 5000);
    cleanup(() => window.clearTimeout(timer));
});

onMounted(() => {
    if (window.IntersectionObserver) {
        observer = new IntersectionObserver(([entry]) => { visible.value = entry.isIntersecting; });
        observer.observe(root.value);
    } else {
        visible.value = true;
    }
    document.addEventListener('visibilitychange', updateVisibility);
    if (!props.preview) colibriEventBus.on('media:pause-all', pauseForOtherVideo);
});
onBeforeUnmount(() => {
    observer?.disconnect();
    document.removeEventListener('visibilitychange', updateVisibility);
    if (!props.preview) colibriEventBus.off('media:pause-all', pauseForOtherVideo);
    cancelFrameReveal();
    attachedVideo = null;
    playback?.destroy();
});
</script>
