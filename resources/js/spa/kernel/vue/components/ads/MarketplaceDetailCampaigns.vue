<template>
    <section v-if="campaigns.length" class="px-4 pb-5" aria-labelledby="marketplace-sponsored-title">
        <h2 id="marketplace-sponsored-title" class="mb-3 text-par-l font-semibold text-lab-pr2">Sponsored</h2>
        <div class="grid grid-cols-2 gap-3 xl:grid-cols-3">
            <MarketplaceDetailCampaignCard v-for="campaign in campaigns" :key="campaign.delivery_id"
                :ad-data="campaign" :desktop="desktop" :class="{ 'col-span-2 sm:col-span-1': campaign.engagement_post }" @hide="removeCampaign" />
        </div>
    </section>
</template>

<script setup>
import { ref, watch } from 'vue';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
import MarketplaceDetailCampaignCard from './MarketplaceDetailCampaignCard.vue';

const props = defineProps({ productId: { type: String, required: true }, desktop: Boolean });
const campaigns = ref([]);

watch(() => props.productId, async (productId, _, cleanup) => {
    campaigns.value = [];
    const controller = new AbortController();
    cleanup(() => controller.abort());
    try {
        const response = await colibriAPI().ads().params({ limit: 4 }).withSignal(controller.signal)
            .getFrom(`marketplace-detail/${encodeURIComponent(productId)}`);
        campaigns.value = (response.data.data || []).filter(campaign => campaign?.click_url && campaign?.delivery_id);
    } catch (_) {
        // A failed or disabled sponsored slot must not interrupt the product page.
    }
}, { immediate: true });

function removeCampaign(id) {
    campaigns.value = campaigns.value.filter(campaign => campaign.id !== id);
}
</script>
