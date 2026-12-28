<template>
    <component
        v-if="adData.engagement_post"
        :is="desktop ? DesktopPublication : MobilePublication"
        :key="adData.engagement_post.id"
        :post-data="adData.engagement_post"
        :campaign-tracking="adData"
        actions-only
    />
</template>

<script setup>
import { defineAsyncComponent } from 'vue';

defineProps({ adData: { type: Object, required: true }, desktop: Boolean });

const DesktopPublication = defineAsyncComponent(() => import('@D/components/timeline/feed/TimelinePublication.vue'));
const MobilePublication = defineAsyncComponent(() => import('@M/components/timeline/feed/TimelinePublication.vue'));
</script>
