import { onBeforeUnmount, ref } from 'vue';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';

export function useStoryAdSlot() {
    const groups = new Set();
    const storyAd = ref(null);
    let requested = false;
    let candidate = null;
    let controller;
    let closed = false;

    function visitStory(id) {
        if (!id || groups.has(id)) return;
        groups.add(id);
        if (groups.size !== 3 || requested) return;

        requested = true;
        controller = new AbortController();
        colibriAPI().ads().params({ placement: 'stories' }).withSignal(controller.signal).getFrom('ad')
            .then(response => {
                const ad = response.data.data;
                if (!closed && ad?.placement === 'stories' && ad.media_url) candidate = ad;
            }).catch(() => {});
    }

    function showStoryAd() {
        if (groups.size !== 3) return false;
        closed = true;
        controller?.abort();
        if (!candidate) return false;
        storyAd.value = candidate;
        candidate = null;
        return true;
    }

    onBeforeUnmount(() => controller?.abort());

    return { storyAd, visitStory, showStoryAd };
}
