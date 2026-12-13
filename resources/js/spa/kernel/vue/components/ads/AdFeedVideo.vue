<template>
    <div class="relative w-full overflow-hidden" :style="frameStyle">
        <img v-if="poster" :key="poster" :src="poster" alt="" aria-hidden="true" class="hidden" @load="readPoster">
        <video ref="player" :src="source" :poster="poster || undefined" class="absolute inset-0 size-full object-cover"
            controls muted playsinline preload="metadata" @loadedmetadata="readVideo" @resize="readVideo"></video>
    </div>
</template>

<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { campaignFeedVideoStyle } from '@/kernel/services/media/ad-presentation.js';

const props = defineProps({
    source: { type: String, required: true },
    poster: String,
    metadata: Object,
    autoplayWhenVisible: Boolean,
});
const player = ref(null);
const dimensions = ref(null);
const posterDimensions = ref(null);
const frameStyle = computed(() => campaignFeedVideoStyle(
    props.metadata, dimensions.value, posterDimensions.value?.url === props.poster ? posterDimensions.value : null,
));

function readPoster({ target }) {
    posterDimensions.value = { url: props.poster, width: target.naturalWidth, height: target.naturalHeight };
}

function readVideo({ target }) {
    if (target.videoWidth && target.videoHeight) {
        dimensions.value = { width: target.videoWidth, height: target.videoHeight };
    }
}

let observer;
onMounted(() => {
    if (!props.autoplayWhenVisible || !window.IntersectionObserver) return;
    observer = new IntersectionObserver(([entry]) => {
        if (!player.value) return;
        if (entry.intersectionRatio >= 0.5) player.value.play().catch(() => {});
        else player.value.pause();
    }, { threshold: [0, 0.5] });
    observer.observe(player.value);
});
onUnmounted(() => observer?.disconnect());
</script>
