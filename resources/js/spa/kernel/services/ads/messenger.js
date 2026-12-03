import { ref } from 'vue';
import { useRouter } from 'vue-router';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';

const entries = new Map();
const entryKey = (viewerId, chatId, adId) => `zulors:ad-messenger:${viewerId}:${chatId}:${adId}`;

export function getAdMessageEntry(viewerId, chatId, adId) {
    if (!viewerId) return null;
    const key = entryKey(viewerId, chatId, adId);
    if (entries.has(key)) return entries.get(key);
    try {
        const entry = JSON.parse(sessionStorage.getItem(key) || 'null');
        if (entry) entries.set(key, entry);
        return entry;
    } catch {
        return null;
    }
}

export function saveAdMessageEntry(entry) {
    const key = entryKey(entry.viewer_id, entry.chat_id, entry.adId);
    entries.set(key, entry);
    try {
        sessionStorage.setItem(key, JSON.stringify(entry));
    } catch {
        // Keep the draft in memory if browser storage is unavailable.
    }
}

export function clearAdMessageEntry(entry) {
    const key = entryKey(entry.viewer_id, entry.chat_id, entry.adId);
    if (entries.get(key) !== entry) return;
    entries.delete(key);
    try {
        sessionStorage.removeItem(key);
    } catch {
        // The in-memory draft has already been discarded.
    }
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
