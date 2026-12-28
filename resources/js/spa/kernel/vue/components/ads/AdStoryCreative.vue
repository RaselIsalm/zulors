<template>
    <div ref="root" class="story-gesture-surface relative mx-auto h-full max-w-[420px] overflow-hidden bg-black text-white">
        <video v-if="adData.media_type === 'video'" :src="adData.media_url" :poster="adData.thumbnail_url"
            class="size-full object-cover" autoplay muted playsinline @ended="finish" @error="finish" />
        <img v-else :src="adData.media_url" :alt="adData.headline" class="size-full object-cover"
            @load="startImageTimer" @error="finish">
        <header data-story-interactive class="absolute inset-x-0 top-0 flex items-center justify-between bg-black/60 p-4">
            <span>{{ adData.advertiser?.name }} · Sponsored</span>
            <button type="button" class="min-h-11 px-3" @click="finish">Skip</button>
        </header>
        <div data-story-interactive class="absolute inset-x-0 bottom-0 flex items-center gap-3 bg-black/60 p-4">
            <AdPlacementCta v-if="adData.click_url" :ad-data="adData" />
            <AdDisclosureMenu :ad-data="adData" placement="stories" @hide="finish" />
        </div>
    </div>
</template>

<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';
import AdDisclosureMenu from './AdDisclosureMenu.vue';
import AdPlacementCta from './AdPlacementCta.vue';
import { useAdViewability } from '@/kernel/services/media/ad-viewability.js';

const props = defineProps({ adData: { type: Object, required: true } });
const emit = defineEmits(['finish']);
const root = ref(null);
let timer;
let timerStartedAt = 0;
let timerRemaining = 15000;
let finished = false;
const pauseReasons = new Set();
const externalPauseResumes = new Map();

function clearTimer() {
    if (timer) clearTimeout(timer);
    timer = null;
}

function scheduleTimer(duration = timerRemaining) {
    clearTimer();
    if (finished || pauseReasons.size) return;
    timerRemaining = Math.max(0, duration);
    timerStartedAt = Date.now();
    timer = setTimeout(finish, timerRemaining);
}

function finish() {
    if (finished) return;
    finished = true;
    clearTimer();
    emit('finish');
}

function startImageTimer() {
    timerRemaining = 6000;
    scheduleTimer();
}

function pauseForGesture(reason) {
    if (finished) return false;
    const shouldResume = pauseReasons.size === 0;
    pauseReasons.add(reason);
    if (shouldResume) {
        if (timer) timerRemaining = Math.max(0, timerRemaining - (Date.now() - timerStartedAt));
        clearTimer();
        root.value?.querySelector('video')?.pause?.();
    }
    return shouldResume;
}

function resumeAfterGesture(reason, shouldResume) {
    pauseReasons.delete(reason);
    if (!pauseReasons.size && !finished) {
        scheduleTimer();
        const video = root.value?.querySelector('video');
        const playback = video?.play?.();
        playback?.catch?.(() => {});
    }
}

function suspendFor(reason) {
    if (externalPauseResumes.has(reason)) return;
    externalPauseResumes.set(reason, pauseForGesture(reason));
}

function resumeFor(reason) {
    if (!externalPauseResumes.has(reason)) return;
    const shouldResume = externalPauseResumes.get(reason);
    externalPauseResumes.delete(reason);
    resumeAfterGesture(reason, shouldResume);
}

function handleVisibilityChange() {
    if (document.hidden) suspendFor('document-hidden');
    else resumeFor('document-hidden');
}

function handleAppPause() { suspendFor('app-background'); }
function handleAppResume() { resumeFor('app-background'); }

defineExpose({ pauseForGesture, resumeAfterGesture });
onMounted(() => {
    scheduleTimer(15000);
    document.addEventListener('visibilitychange', handleVisibilityChange);
    window.addEventListener('zulors:app-pause', handleAppPause);
    window.addEventListener('zulors:app-resume', handleAppResume);
});
onBeforeUnmount(() => {
    clearTimer();
    root.value?.querySelector('video')?.pause?.();
    document.removeEventListener('visibilitychange', handleVisibilityChange);
    window.removeEventListener('zulors:app-pause', handleAppPause);
    window.removeEventListener('zulors:app-resume', handleAppResume);
});
useAdViewability(root, () => props.adData, 'stories');
</script>

<style scoped>
.story-gesture-surface {
    touch-action: none;
    user-select: none;
    -webkit-user-select: none;
}
</style>
