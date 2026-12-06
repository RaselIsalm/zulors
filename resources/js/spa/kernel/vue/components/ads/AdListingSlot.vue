<template>
    <aside v-if="ad" ref="root" class="relative mx-4 my-3 overflow-hidden rounded-xl border border-bord-pr bg-bg-pr">
        <a :href="ad.click_url" class="block">
            <AdCompactCreative :ad-data="ad" :ad-label="placement === 'jobs' ? 'Jobs' : 'Marketplace'" />
        </a>
        <div class="absolute right-2 top-2">
            <AdDisclosureMenu :ad-data="ad" :placement="placement" @hide="ad = null" />
        </div>
    </aside>
</template>

<script setup>
import { ref, watch } from 'vue';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
import { useAdViewability } from '@/kernel/services/media/ad-viewability.js';
import AdCompactCreative from './AdCompactCreative.vue';
import AdDisclosureMenu from './AdDisclosureMenu.vue';

const props = defineProps({ placement: { type: String, required: true }, context: String });
const root = ref(null);
const ad = ref(null);

watch(() => [props.placement, props.context], async ([placement, context], _, cleanup) => {
    ad.value = null;
    let current = true;
    cleanup(() => { current = false; });
    try {
        const response = await colibriAPI().ads().params({ placement, context_topics: context ? [context] : [] }).getFrom('ad');
        const data = response.data.data;
        if (current && data?.click_url) {
            ad.value = { ...data, media_type: 'image', placement_creative: null };
        }
    } catch {
        // Listings remain available if the sponsored slot cannot load.
    }
}, { immediate: true });

useAdViewability(root, () => ad.value, props.placement);
</script>
