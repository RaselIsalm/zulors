<template>
    <div ref="frame" class="ad-preview-video" :class="{ 'is-reel': reel }" :style="frameStyle">
        <img v-if="poster" class="ad-preview-video-poster-probe" :src="poster" alt="" aria-hidden="true"
            @load="syncPosterDimensions">
        <video ref="video" :poster="poster || undefined" :style="crop" :aria-label="labels.video"
            @loadedmetadata="syncTime" @resize="syncTime" @durationchange="syncTime" @timeupdate="syncTime"
            preload="none" muted playsinline
            @canplay="resumeAttachedStream"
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
import { campaignFeedVideoStyle } from '@/kernel/services/media/ad-presentation.js';
import { normalizeVideoDimensions } from '@/kernel/services/media/video-metadata.js';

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
let localProbe;
const frameStyle = computed(() => {
    if (props.reel) return null;
    const posterSize = posterDimensions.value?.source === props.poster ? posterDimensions.value : null;
    return campaignFeedVideoStyle(props.metadata, dimensions.value, posterSize);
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
    releaseLocalProbe();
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
    recordDimensions(player);
}

function recordDimensions(player) {
    if (!player.videoWidth || !player.videoHeight) return;
    if (player.videoWidth === dimensions.value?.width && player.videoHeight === dimensions.value?.height) return;
    dimensions.value = { width: player.videoWidth, height: player.videoHeight };
}

function releaseLocalProbe() {
    if (!localProbe) return;
    localProbe.onloadedmetadata = localProbe.onerror = null;
    localProbe.removeAttribute('src');
    localProbe.load();
    localProbe = null;
}

function seek(event) {
    video.value.currentTime = Number(event.target.value);
}

function pauseWhenHidden() {
    if (document.hidden) pause();
}

onMounted(() => {
    if (!props.reel && props.source.startsWith('blob:') && !normalizeVideoDimensions(props.metadata ?? {})) {
        localProbe = document.createElement('video');
        localProbe.preload = 'metadata';
        localProbe.onloadedmetadata = () => {
            if (!started.value) recordDimensions(localProbe);
            releaseLocalProbe();
        };
        localProbe.onerror = releaseLocalProbe;
        localProbe.src = props.source;
    }
    if (window.IntersectionObserver) {
        observer = new IntersectionObserver(([entry]) => {
            if (!entry.isIntersecting || entry.intersectionRatio === 0) pause();
        });
        observer.observe(frame.value);
    }
    document.addEventListener('visibilitychange', pauseWhenHidden);
});

onBeforeUnmount(() => {
    releaseLocalProbe();
    observer?.disconnect();
    document.removeEventListener('visibilitychange', pauseWhenHidden);
    pause();
    playback?.destroy();
});

defineExpose({ pause });
</script>
