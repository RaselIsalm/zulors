import { ref } from 'vue';
import { useRouter } from 'vue-router';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';

const entries = new Map();

export function getAdMessageEntry(chatId, adId) {
    return entries.get(`${chatId}:${adId}`);
}

export function saveAdMessageEntry(entry) {
    entries.set(`${entry.chat_id}:${entry.adId}`, entry);
}

export function clearAdMessageEntry(entry) {
    const key = `${entry.chat_id}:${entry.adId}`;
    if (entries.get(key) === entry) entries.delete(key);
}

export async function openAdMessage(adId, placement, deliveryId, refresh = {}) {
    const { data } = await colibriAPI().ads().params({ placement }).with({
        placement,
        delivery_id: deliveryId || null,
        ...refresh,
    }).sendTo(`${adId}/message-entry`);
    return data.data;
}

export function useAdMessageNavigation() {
    const router = useRouter();
    const openingMessage = ref(false);

    async function openMessage(event, ad) {
        if (ad?.destination_type !== 'zulors_message' || !ad.click_url || event.defaultPrevented
            || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;

        event.preventDefault();
        if (openingMessage.value) return;

        openingMessage.value = true;
        const url = new URL(ad.click_url, window.location.origin);
        try {
            await router.push({ name: 'ad_message_entry', params: { ad_id: ad.id }, query: Object.fromEntries(url.searchParams) });
        } finally {
            openingMessage.value = false;
        }
    }

    return { openMessage, openingMessage };
}
