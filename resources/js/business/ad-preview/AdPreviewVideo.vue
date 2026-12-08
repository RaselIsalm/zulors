<template>
    <div ref="frame" class="ad-preview-video" :class="{ 'is-reel': reel }" :style="frameStyle">
        <img v-if="poster && !reel" class="ad-preview-video-backdrop" :src="poster" alt="" aria-hidden="true"
            @load="syncPosterDimensions">
        <video ref="video" :poster="poster || undefined" :style="crop" :aria-label="labels.video"
            preload="none" muted playsinline
            @canplay="resumeAttachedStream" @loadedmetadata="syncTime" @durationchange="syncTime" @timeupdate="syncTime"
            @playing="playing = true; waiting = false" @pause="playing = false; waiting = false"
            @waiting="waiting = playing || waiting" @ended="playing = false; waiting = false" @error="fail"
            @volumechange="muted = video.muted"></video>
        <button v-if="!started" type="button" class="ad-video-start" @click="play">
            <SvgIcon name="play" type="solid" classes="size-5" aria-hidden="true" />
            {{ labels.play }}
        </button>
        <div v-else class="ad-video-controls">
            <button type="button" :aria-label="playing || waiting ? labels.pause : labels.play" @click="playing || waiting ? pause() : play()">
                <SvgIcon :name="playing || waiting ? 'pause' : 'play'" type="solid" classes="size-5" aria-hidden="true" />
            </button>
            <input type="range" min="0" :max="duration || 0" step="0.1" :value="time" :disabled="!duration"
                :aria-label="labels.seek" @input="seek">
            <button type="button" :aria-label="muted ? labels.unmute : labels.mute" @click="video.muted = !video.muted">
                <SvgIcon :name="muted ? 'volume-x' : 'volume-max'" type="line" classes="size-5" aria-hidden="true" />
            </button>
        </div>
        <p v-if="waiting" role="status" class="ad-video-feedback">{{ labels.buffering }}</p>
        <div v-if="error" class="ad-video-feedback" role="alert">
            <p>{{ labels.error }}</p>
            <button type="button" @click="play">{{ labels.retry }}</button>
        </div>
    </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import SvgIcon from '@/kernel/vue/components/icons/SvgIcon.vue';
import { buildAdaptiveVideoSource } from '@/kernel/services/media/adaptive-video/index.js';
import { createAdaptiveVideoPlaybackController } from '@/kernel/services/media/adaptive-video/playback.js';
import { useMediaPreviewBounds } from '@/kernel/vue/composables/media-preview-bounds.js';

const props = defineProps({
    source: { type: String, required: true },
    poster: String,
    metadata: Object,
    crop: Object,
    reel: Boolean,
    labels: { type: Object, required: true },
});

const frame = ref(null);
const video = ref(null);
const { bounds } = useMediaPreviewBounds(frame, 340);
const started = ref(false);
const playing = ref(false);
const waiting = ref(false);
const error = ref(false);
const muted = ref(true);
const duration = ref(0);
const time = ref(0);
const dimensions = ref(null);
const posterDimensions = ref(null);
let observer;
let playAttempt = 0;
let playback;
let waitingForStream = false;
const frameStyle = computed(() => {
    if (props.reel) return null;
    const size = dimensions.value || props.metadata?.display_dimensions || props.metadata?.dimensions;
    const posterRatio = posterDimensions.value?.source === props.poster
        ? posterDimensions.value.width / posterDimensions.value.height : 0;
    const ratio = size?.width > 0 && size?.height > 0 ? size.width / size.height
        : Number(props.metadata?.aspect_ratio) || posterRatio || (props.metadata?.is_portrait ? 9 / 16 : 1);
    const safeRatio = Math.max(1 / 3, Math.min(3, Number.isFinite(ratio) && ratio > 0 ? ratio : 1));
    const width = Number(bounds.value.width || 0);
    const viewportHeight = Number(bounds.value.height || 0);
    const maxHeight = Math.min(400, Math.max(160, window.innerHeight * 0.54), viewportHeight || 400);
    if (width <= 0) return { width: '100%', aspectRatio: String(safeRatio), maxHeight: 'min(25rem, 54svh)' };
    const fittedWidth = Math.min(width, maxHeight * safeRatio);
    return { width: `${fittedWidth}px`, height: `${fittedWidth / safeRatio}px`, aspectRatio: String(safeRatio) };
});

function syncPosterDimensions(event) {
    const image = event.target;
    if (image.naturalWidth > 0 && image.naturalHeight > 0) {
        posterDimensions.value = { source: props.poster, width: image.naturalWidth, height: image.naturalHeight };
    }
}

function fail() {
    waitingForStream = false;
    waiting.value = false;
    playing.value = false;
    error.value = true;
}

async function play() {
    if (!video.value) return;
    const player = video.value;
    const reload = error.value || !started.value;
    started.value = true;
    error.value = false;
    waiting.value = true;
    if (reload) {
        const source = buildAdaptiveVideoSource({ source_url: props.source });
        playback?.destroy();
        playback = createAdaptiveVideoPlaybackController(player, { onFatalError: fail });
        waitingForStream = source.transport === 'hls';
        if (!playback.attach(source)) return fail();
        if (waitingForStream) return;
    }
    await playAttachedVideo();
}

async function playAttachedVideo() {
    const attempt = ++playAttempt;
    try {
        await video.value.play();
    } catch {
        if (attempt === playAttempt) fail();
    }
}

function resumeAttachedStream() {
    if (!waitingForStream) return;
    waitingForStream = false;
    playAttachedVideo();
}

function pause() {
    playAttempt++;
    waitingForStream = false;
    video.value?.pause();
    playing.value = false;
    waiting.value = false;
}

function syncTime() {
    const player = video.value;
    if (!player) return;
    duration.value = Number.isFinite(player.duration) ? player.duration : 0;
    time.value = player.currentTime;
    if (player.videoWidth && player.videoHeight) dimensions.value = { width: player.videoWidth, height: player.videoHeight };
}

function seek(event) {
    video.value.currentTime = Number(event.target.value);
}

function pauseWhenHidden() {
    if (document.hidden) pause();
}

onMounted(() => {
    if (window.IntersectionObserver) {
        observer = new IntersectionObserver(([entry]) => {
            if (!entry.isIntersecting || entry.intersectionRatio === 0) pause();
        });
        observer.observe(frame.value);
    }
    document.addEventListener('visibilitychange', pauseWhenHidden);
});

onBeforeUnmount(() => {
    observer?.disconnect();
    document.removeEventListener('visibilitychange', pauseWhenHidden);
    pause();
    playback?.destroy();
});

defineExpose({ pause });
</script>
