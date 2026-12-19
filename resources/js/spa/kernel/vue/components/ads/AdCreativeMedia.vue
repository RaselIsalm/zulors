<template>
    <div v-if="items.length">
        <div v-if="selected?.type !== 'video' && images.length" :data-ad-creative-id="images[0].id" data-ad-creative-type="image">
            <slot name="images" :items="images">
                <AdImageViewer :items="images" :alt="alt" :title="labels.gallery" post-layout :open-label="labels.open_image"
                    :previous-label="labels.previous_image" :next-label="labels.next_image" :close-label="labels.close" />
            </slot>
        </div>
        <slot v-else-if="selected?.type === 'video'" name="video" :item="selected">
            <AdMediaSequence :key="selected.source_url" :items="[selected]" :alt="alt" :labels="labels" />
        </slot>
        <div v-if="choose" class="flex flex-wrap gap-2 p-2" role="group" :aria-label="labels.media_selection || 'Creative media'">
            <button v-for="(item, index) in items" :key="item.id" type="button"
                class="grid size-11 place-items-center overflow-hidden rounded-lg border border-bord-pr focus-visible:outline-2"
                :aria-label="(item.type === 'video' ? (labels.video || 'Video') : (labels.image || 'Image')) + ' ' + (index + 1)"
                :aria-pressed="item.id === selected?.id" @click="selectedId = item.id">
                <img v-if="item.thumbnail_url || item.type !== 'video'" :src="item.thumbnail_url || item.source_url"
                    class="size-full object-cover" alt="" loading="lazy">
                <span v-else aria-hidden="true">▶ {{ index + 1 }}</span>
            </button>
        </div>
    </div>
</template>

<script setup>
import { computed, defineAsyncComponent, ref } from 'vue';
import AdImageViewer from './AdImageViewer.vue';

const AdMediaSequence = defineAsyncComponent(() => import('./AdMediaSequence.vue'));

const props = defineProps({
    items: { type: Array, required: true },
    alt: { type: String, default: '' },
    labels: { type: Object, default: () => ({}) },
});
const selectedId = ref(null);
const selected = computed(() => props.items.find(item => item.id === selectedId.value) ?? props.items[0]);
const images = computed(() => props.items.filter(item => ['image', 'gif'].includes(item.type)));
const choose = computed(() => props.items.length > 1 && props.items.some(item => item.type === 'video'));
</script>
