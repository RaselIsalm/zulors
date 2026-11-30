<template>
    <div class="relative flex aspect-square w-[min(68vw,256px)] items-center justify-center overflow-hidden rounded-lg bg-black text-white" aria-label="Media preview">
        <img v-if="media.thumbnail_url" :src="media.thumbnail_url" alt="" class="absolute inset-0 h-full w-full object-cover opacity-40">
        <span class="sr-only">Media preview</span>
    </div>
</template>

<script setup>
defineProps({ media: { type: Object, required: true } });
</script>
