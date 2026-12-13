import { computed, watch, onBeforeUnmount } from 'vue';
import { useAdViewability } from '../media/ad-viewability.js';

export function useSponsoredReel(props, root, sendEvent) {
    const creative = computed(() => props.adData.placement_creative || {});
    const items = computed(() => {
        if (props.adData.creative_items?.length) return props.adData.creative_items;
        const type = creative.value.media_type || props.adData.media_type;
        const source = type === 'video' ? creative.value.video_url || props.adData.video_url : creative.value.media_url || props.adData.media_url;
        return source ? [{
            id: props.adData.creative_asset_id, type, source_url: source,
            thumbnail_url: creative.value.thumbnail_url || props.adData.thumbnail_url,
            metadata: creative.value.metadata || props.adData.media_metadata,
        }] : [];
    });
    const isPostCreative = computed(() => (!props.adData.creative_items?.length
        || items.value.length === 1 && items.value[0].type === 'video')
        && (creative.value.kind === 'post' || !creative.value.kind && props.adData.source_type === 'post')
        && Boolean(creative.value.source_post || props.adData.source_post));

    let opened = false;
    let started = false;
    let threeSeconds = false;
    let completed = false;
    let lastPlayer;
    let lastTime = 0;
    let watchTime = 0;
    let unreported = 0;

    function flushWatchTime() {
        if (unreported > 0) sendEvent('video_watch', { watch_time_seconds: unreported });
        unreported = 0;
    }

    watch(() => props.active, active => {
        if (active && !opened) {
            opened = true;
            sendEvent('reel_open');
        } else if (!active) {
            flushWatchTime();
        }
    }, { immediate: true });

    useAdViewability(root, () => props.adData, 'reels', () => props.active);
    onBeforeUnmount(flushWatchTime);

    function handlePlaying(event) {
        lastPlayer = event.target;
        lastTime = event.target.currentTime;
        if (!started) {
            started = true;
            sendEvent('video_start');
        }
    }

    function handleEnded() {
        if (completed) return;
        completed = true;
        sendEvent('completed_view', { watch_time_seconds: watchTime, completion_rate: 1 });
    }

    function handleTimeUpdate({ target }) {
        if (!props.active || document.hidden || target !== lastPlayer || target.seeking) return;
        const elapsed = target.currentTime - lastTime;
        lastTime = target.currentTime;
        if (elapsed > 0 && elapsed <= 1) {
            watchTime += elapsed;
            unreported += elapsed;
        }
        if (unreported >= 3) flushWatchTime();
        if (watchTime >= 3 && !threeSeconds) {
            threeSeconds = true;
            sendEvent('three_second_view', { watch_time_seconds: watchTime });
        }
        if (target.loop && target.duration > 0 && target.currentTime / target.duration >= 0.95) handleEnded();
    }

    return { items, isPostCreative, handlePlaying, handleTimeUpdate, handleEnded };
}
