import { ingestTimelineTelemetryEvents } from '@/kernel/services/events/index.js';
import { watch } from 'vue';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';

export function useAdViewability(root, ad, placement, active = () => true) {
    let reportedDelivery;
    watch(() => [root.value, ad()?.delivery_id, active()], ([element, delivery, enabled], _, cleanup) => {
        if (!element || !delivery || !enabled || reportedDelivery === delivery || !window.IntersectionObserver) return;

        const telemetry = (event_type, metadata={}) => {
            if(ad()?.delivery_measurement_enabled) ingestTimelineTelemetryEvents([{event_type,object_type:'ad_delivery',object_id:delivery,surface:placement,metadata:{creative_version:ad().delivery_creative_version,...metadata}}]);
        };
        telemetry('ad_render');
        const mediaError=()=>telemetry('ad_playback_error',{reason:'media_error'});
        const firstFrame=()=>telemetry('ad_first_frame');
        element.addEventListener('error',mediaError,true);
        element.addEventListener('playing',firstFrame,true);
        const legacyVideo = (ad().placement_creative?.media_type || ad().media_type) === 'video';
        let observed;
        let ratio = 0;
        let visibleSince = null;
        let observer;
        let retryTimer;
        let disposed = false;
        const sendViewability = (payload, attempt = 0) => {
            colibriAPI().ads().params({ placement }).with(payload).sendTo('deliveries/' + delivery + '/viewable')
                .then(()=>{reportedDelivery=delivery;})
                .catch(error => {
                    const status = error?.response?.status;
                    if (! disposed && (!status || status === 429 || status >= 500) && error?.code !== 'ERR_CANCELED' && attempt < 3) {
                        retryTimer = window.setTimeout(() => sendViewability(payload, attempt + 1), 750 * (2 ** attempt));
                    }
                });
        };
        const reset = () => { visibleSince = null; };
        const track = () => {
            const sequence = element.querySelector('[data-ad-media-sequence]');
            const creative = element.querySelector('[data-ad-creative-id]');
            const media = sequence ? sequence.querySelector('video') || sequence.querySelector('img:not([aria-hidden="true"])')
                : creative?.querySelector('img:not([aria-hidden="true"])') || creative
                || (legacyVideo ? element.querySelector('video') : null) || element.querySelector('[data-ad-gallery]')
                || (placement === 'marketplace_detail' ? null : element);
            if (!media) {
                reset();
                return;
            }
            const isVideo = media.tagName === 'VIDEO' || !sequence && !creative && legacyVideo;
            const video = media.tagName === 'VIDEO' ? media : null;
            const assetId = Number(media.dataset.adCreativeId || creative?.dataset.adCreativeId);
            const threshold = isVideo ? 2000 : 1000;
            if (observed !== media) {
                observer?.disconnect();
                ratio = 0;
                reset();
                observed = media;
                observer = new IntersectionObserver(([entry]) => {
                    ratio = entry?.intersectionRatio || 0;
                    if (ratio < 0.5) reset();
                }, { threshold: [0, 0.5] });
                observer.observe(media);
            }

            if (document.hidden || ratio < 0.5 || (isVideo && (!video || video.paused || video.seeking
                || video.readyState < 3 || video.dataset.adAwaitingFrame === 'true'))
                || (media.tagName === 'IMG' && (!media.complete || !media.naturalWidth))) {
                reset();
                return;
            }

            const time = performance.now();
            visibleSince ??= time;
            if (time - visibleSince < threshold) return;

            telemetry('ad_exposure',{viewport_ratio:ratio,visible_ms:Math.floor(time-visibleSince),is_video:isVideo});
            window.clearInterval(timer);
            observer.disconnect();
            sendViewability({ visible_ratio: ratio, visible_seconds: (time - visibleSince) / 1000, is_video: isVideo,
                ...(Number.isSafeInteger(assetId) && assetId > 0 ? { visible_creative_asset_id: assetId } : {}) });
        };

        const interruptions = ['pause', 'waiting', 'seeking', 'emptied'];
        interruptions.forEach(name => element.addEventListener(name, reset, true));
        document.addEventListener('visibilitychange', reset);
        const timer = window.setInterval(track, 100);
        track();

        cleanup(() => {
            disposed = true;
            element.removeEventListener('error',mediaError,true);
            element.removeEventListener('playing',firstFrame,true);
            window.clearTimeout(retryTimer);
            window.clearInterval(timer);
            observer?.disconnect();
            document.removeEventListener('visibilitychange', reset);
            interruptions.forEach(name => element.removeEventListener(name, reset, true));
        });
    }, { flush: 'post', immediate: true });
}
