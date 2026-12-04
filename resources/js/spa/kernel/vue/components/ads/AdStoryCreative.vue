<template>
    <div ref="root" class="relative mx-auto h-full max-w-[420px] overflow-hidden bg-black text-white">
        <video v-if="adData.media_type === 'video'" :src="adData.media_url" :poster="adData.thumbnail_url"
            class="size-full object-cover" autoplay muted playsinline @ended="emit('finish')" @error="emit('finish')" />
        <img v-else :src="adData.media_url" :alt="adData.headline" class="size-full object-cover"
            @load="startImageTimer" @error="emit('finish')">
        <header class="absolute inset-x-0 top-0 flex items-center justify-between bg-black/60 p-4">
            <span>{{ adData.advertiser?.name }} · Sponsored</span>
            <button type="button" class="min-h-11 px-3" @click="emit('finish')">Skip</button>
        </header>
        <div class="absolute inset-x-0 bottom-0 flex items-center gap-3 bg-black/60 p-4">
            <AdPlacementCta v-if="adData.click_url" :ad-data="adData" />
            <AdDisclosureMenu :ad-data="adData" placement="stories" @hide="emit('finish')" />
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

function startImageTimer() {
    clearTimeout(timer);
    timer = setTimeout(() => emit('finish'), 6000);
}

onMounted(() => { timer = setTimeout(() => emit('finish'), 15000); });
onBeforeUnmount(() => clearTimeout(timer));
useAdViewability(root, () => props.adData, 'stories');
</script>
