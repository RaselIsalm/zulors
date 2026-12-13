<template>
    <SponsoredSidebarCard v-if="ad" :ad-data="ad" :ad-label="$t('labels.ad')" />
</template>

<script setup>
import { onMounted, ref } from 'vue';
import { useAdStore } from '@M/store/ad/ad.store.js';
import SponsoredSidebarCard from '@/kernel/vue/components/ads/SponsoredSidebarCard.vue';

const adStore = useAdStore();
const ad = ref(null);

onMounted(async () => {
    ad.value = await adStore.fetchAd('sidebar');
});
</script>
