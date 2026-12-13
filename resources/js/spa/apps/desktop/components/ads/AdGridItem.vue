<template>
    <SponsoredSidebarCard v-if="adStore.ad" :ad-data="adStore.ad" :ad-label="$t('labels.ad')" desktop />
</template>

<script setup>
import { onMounted, onUnmounted } from 'vue';
import { useAdStore } from '@D/store/ad/ad.store.js';
import SponsoredSidebarCard from '@/kernel/vue/components/ads/SponsoredSidebarCard.vue';

const adStore = useAdStore();
let refresh;

onMounted(() => {
    void adStore.fetchAd('sidebar');
    refresh = window.setInterval(() => adStore.fetchAd('sidebar'), 5 * 60 * 1000);
});

onUnmounted(() => window.clearInterval(refresh));
</script>
