<template>
    <aside v-if="ad" v-show="!ad.engagement_post?.meta?.engagement_unavailable" ref="root" :data-campaign-id="ad.id" :data-campaign-placement="placement" class="relative mx-4 my-3 rounded-xl border border-bord-pr bg-bg-pr">
        <a :href="ad.click_url" class="block">
            <AdCompactCreative :ad-data="ad" :ad-label="placement === 'jobs' ? 'Jobs' : 'Marketplace'" />
        </a>
        <AdPostActions :ad-data="ad" :desktop="desktop" />
        <div class="absolute right-2 top-2">
            <AdDisclosureMenu :ad-data="ad" :placement="placement" @hide="ad = null" />
        </div>
    </aside>
</template>

<script setup>
import AdPostActions from './AdPostActions.vue';
import { ref, watch } from 'vue';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
import { useAdViewability } from '@/kernel/services/media/ad-viewability.js';
import AdCompactCreative from './AdCompactCreative.vue';
import AdDisclosureMenu from './AdDisclosureMenu.vue';

const props = defineProps({ placement: { type: String, required: true }, context: String, filter: Object, desktop: Boolean });
const root = ref(null);
const ad = ref(null);

const targetFilter = () => JSON.stringify(props.placement === 'marketplace' ? {
    country_code: props.filter?.country_code,
    city: props.filter?.city,
    division_code: props.filter?.division_code,
    district_code: props.filter?.district_code,
    upazila_code: props.filter?.upazila_code,
    area: props.filter?.area,
    query: props.filter?.query,
} : {});

watch(() => [props.placement, props.context, targetFilter()], async ([placement, context], _, cleanup) => {
    ad.value = null;
    let current = true;
    cleanup(() => { current = false; });
    try {
        const response = await colibriAPI().ads().params({
            placement,
            context_topics: context ? [context] : [],
            ...(placement === 'marketplace' ? {
                country_code: props.filter?.country_code,
                city: props.filter?.city,
                division_code: props.filter?.division_code,
                district_code: props.filter?.district_code,
                upazila_code: props.filter?.upazila_code,
                area: props.filter?.area,
                query: props.filter?.query,
            } : {}),
        }).getFrom('ad');
        const data = response.data.data;
        if (current && data?.id) {
            ad.value = { ...data, media_type: 'image', placement_creative: null };
        }
    } catch {
        // Listings remain available if the sponsored slot cannot load.
    }
}, { immediate: true });

useAdViewability(root, () => ad.value, props.placement);
</script>
