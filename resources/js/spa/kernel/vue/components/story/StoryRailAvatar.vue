<template>
    <span class="relative flex items-center justify-center overflow-hidden rounded-full bg-[#626b77] text-white" aria-hidden="true">
        <img v-if="showPhoto" v-bind:key="src" v-bind:src="src" v-bind:loading="loading" v-bind:fetchpriority="priority ? 'high' : undefined" class="size-full object-cover" alt="" decoding="async" v-on:error="photoFailed = true">
        <SvgIcon v-else name="user-01" type="solid" classes="size-10"></SvgIcon>
        <span v-if="ring" class="pointer-events-none absolute inset-0 rounded-full border-2" v-bind:class="ring === 'seen' ? 'border-bord-card' : 'border-[#dc3447]'"></span>
    </span>
</template>

<script setup>
    import { computed, ref, watch } from 'vue';

    const props = defineProps({
        src: String,
        ring: String,
        loading: { type: String, default: 'eager' },
        priority: Boolean,
    });

    const photoFailed = ref(false);
    watch(() => props.src, () => {
        photoFailed.value = false;
    });

    const showPhoto = computed(() => {
        if(! props.src || photoFailed.value) return false;

        const defaultAvatar = embedder('config.user.default_avatar');
        if(! defaultAvatar) return true;

        try {
            const base = window.location.href;
            return new URL(props.src, base).pathname !== new URL(defaultAvatar, base).pathname;
        }
        catch {
            return false;
        }
    });
</script>
