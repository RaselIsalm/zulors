<template>
    <section class="mx-auto w-full max-w-xl space-y-4 p-4 sm:p-8">
        <p v-if="loading" role="status" class="text-sm text-lab-sc">
            {{ $t(details ? 'chat.ad_messenger.loading_ad' : 'chat.ad_messenger.opening') }}
        </p>
        <div v-else-if="error" class="space-y-3">
            <p role="alert" class="text-sm text-lab-pr">{{ error }}</p>
            <button v-if="retryable" type="button" class="min-h-11 rounded-lg border border-bord-pr px-4 font-semibold" @click="load">
                {{ $t('chat.ad_messenger.retry') }}
            </button>
        </div>
        <article v-else-if="details && ad" class="space-y-3 text-lab-pr">
            <p class="text-sm text-lab-sc">{{ ad.advertiser }} · {{ $t('labels.ad') }}</p>
            <h1 class="break-words text-2xl font-semibold">{{ ad.title }}</h1>
            <video v-if="ad.video_url" :src="ad.video_url" :poster="ad.thumbnail_url" controls playsinline preload="metadata" class="max-h-[65vh] w-full rounded-xl"></video>
            <img v-else-if="ad.thumbnail_url" :src="ad.thumbnail_url" alt="" class="max-h-[65vh] rounded-xl object-contain">
            <p v-if="ad.description" class="whitespace-pre-wrap break-words">{{ ad.description }}</p>
        </article>
    </section>
</template>

<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
import { getAdMessageEntry, openAdMessage, saveAdMessageEntry } from '@/kernel/services/ads/messenger.js';

const route = useRoute();
const router = useRouter();
const { t } = useI18n();
const loading = ref(true);
const error = ref('');
const retryable = ref(false);
const ad = ref(null);
const details = computed(() => route.name === 'ad_message_details');
let generation = 0;

async function load() {
    const current = ++generation;
    const adId = route.params.ad_id;
    const placement = route.query.placement || 'sidebar';
    const deliveryId = route.query.delivery_id;
    loading.value = true;
    error.value = '';

    try {
        if (details.value) {
            const { data } = await colibriAPI().ads().getFrom(`${adId}/details`);
            if (current === generation) ad.value = data.data;
            return;
        }

        const entry = await openAdMessage(adId, placement, deliveryId);
        if (current !== generation || route.name !== 'ad_message_entry') return;

        const previous = getAdMessageEntry(entry.viewer_id, entry.chat_id, adId);
        saveAdMessageEntry({ ...previous, ...entry, adId, placement });
        await router.replace({ name: 'messenger_chat', params: { chat_id: entry.chat_id }, query: { from_ad: adId } });
    } catch (failure) {
        if (current !== generation) return;
        const status = failure.response?.status;
        if (status === 401) {
            window.location.assign(route.fullPath);
            return;
        }
        retryable.value = !status || status >= 500 || status === 429;
        error.value = retryable.value
            ? t('chat.ad_messenger.try_again')
            : t(status === 403 ? 'chat.ad_messenger.recipient_unavailable' : 'chat.ad_messenger.unavailable');
    } finally {
        if (current === generation) loading.value = false;
    }
}

watch(() => [route.name, route.params.ad_id, route.query.placement, route.query.delivery_id], ([name]) => {
    if (name === 'ad_message_entry' || name === 'ad_message_details') load();
    else generation++;
}, { immediate: true });
</script>
