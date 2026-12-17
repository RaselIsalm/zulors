<template>
    <div v-if="postLayout && items.length > 1" class="ad-preview-post-images">
        <PostContentImageLayout :post-media="items" sponsored-feed is-priority is-selectable @select="open" />
        <button type="button" class="ad-image-control ad-preview-enlarge" :aria-label="openLabel" @click="open(0)">
            <SvgIcon name="image-05" type="line" classes="size-5" aria-hidden="true" />
        </button>
    </div>
    <MediaImageGallery v-else :media-items="items" sponsored-feed is-priority is-selectable @select="open">
        <template #overlay="{ index }">
            <button type="button" class="absolute inset-0 z-10 w-full focus-visible:outline focus-visible:-outline-offset-4" :aria-label="openLabel" @click.stop="open(index)"></button>
        </template>
    </MediaImageGallery>
    <dialog ref="dialog" class="ad-image-dialog rounded-xl border border-bord-pr bg-bg-pr p-4 text-lab-pr2" :aria-label="title" @close="restoreFocus">
        <img v-if="activeImage" class="mx-auto max-h-[70dvh] max-w-full object-contain" :src="activeImage.source_url" :alt="alt">
        <div class="mt-3 flex flex-wrap items-center justify-center gap-3" @keydown.left.prevent="move(-1)" @keydown.right.prevent="move(1)">
            <button v-if="items.length > 1" type="button" class="ad-image-control" :disabled="index === 0" @click="move(-1)">{{ previousLabel }}</button>
            <span v-if="items.length > 1" aria-live="polite">{{ index + 1 }} / {{ items.length }}</span>
            <button v-if="items.length > 1" type="button" class="ad-image-control" :disabled="index >= items.length - 1" @click="move(1)">{{ nextLabel }}</button>
            <button autofocus type="button" class="ad-image-control" @click="dialog.close()">{{ closeLabel }}</button>
        </div>
    </dialog>
</template>

<script setup>
import { computed, defineAsyncComponent, ref } from 'vue';
import PostContentImageLayout from '@/kernel/vue/components/media/image/PostContentImageLayout.vue';
import SvgIcon from '@/kernel/vue/components/icons/SvgIcon.vue';

const MediaImageGallery = defineAsyncComponent(() => import('@/kernel/vue/components/media/image/MediaImageGallery.vue'));

const props = defineProps({
    items: { type: Array, required: true },
    postLayout: Boolean,
    alt: { type: String, default: '' },
    title: { type: String, default: 'Image preview' },
    openLabel: { type: String, default: 'Enlarge image' },
    previousLabel: { type: String, default: 'Previous image' },
    nextLabel: { type: String, default: 'Next image' },
    closeLabel: { type: String, default: 'Close preview' },
});

const dialog = ref(null);
const index = ref(0);
let opener;
const activeImage = computed(() => props.items[index.value]);

function open(selected) {
    opener = document.activeElement;
    index.value = selected;
    dialog.value.showModal();
}

function move(direction) {
    index.value = Math.max(0, Math.min(props.items.length - 1, index.value + direction));
}

function restoreFocus() {
    if (opener instanceof HTMLElement) opener.focus();
}
</script>

<style scoped>
.ad-preview-post-images :deep(img) {
    object-fit: contain;
}
</style>

<style scoped>
.ad-image-dialog { margin: auto; max-width: calc(100% - 1.5rem); }
.ad-image-dialog::backdrop { background: rgb(0 0 0 / 65%); }
.ad-image-control { min-height: 44px; padding: .5rem .75rem; border: 1px solid var(--color-bord-pr); border-radius: .5rem; }
.ad-image-control:disabled { opacity: .5; }
</style>
