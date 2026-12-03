import { watch } from 'vue';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';

export function useAdViewability(root, ad, placement, active = () => true) {
    watch(() => [root.value, ad()?.delivery_id, active()], ([element, delivery, enabled], _, cleanup) => {
        if (!element || !delivery || !enabled || !window.IntersectionObserver) return;

        const isVideo = (ad().placement_creative?.media_type || ad().media_type) === 'video';
        const threshold = isVideo ? 2000 : 1000;
        let observed;
        let ratio = 0;
        let visibleSince = null;
        let observer;
        const reset = () => { visibleSince = null; };
        const track = () => {
            const video = isVideo ? element.querySelector('video') : null;
            const media = video || element.querySelector('[data-ad-gallery], img') || element;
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

            if (document.hidden || ratio < 0.5 || (isVideo && (!video || video.paused || video.seeking || video.readyState < 3))) {
                reset();
                return;
            }

            const time = performance.now();
            visibleSince ??= time;
            if (time - visibleSince < threshold) return;

            window.clearInterval(timer);
            observer.disconnect();
            colibriAPI().ads().params({ placement })
                .with({ visible_ratio: ratio, visible_seconds: (time - visibleSince) / 1000, is_video: isVideo })
                .sendTo('deliveries/' + delivery + '/viewable').catch(() => {});
        };

        const interruptions = ['pause', 'waiting', 'seeking', 'emptied'];
        interruptions.forEach(name => element.addEventListener(name, reset, true));
        document.addEventListener('visibilitychange', reset);
        const timer = window.setInterval(track, 100);
        track();

        cleanup(() => {
            window.clearInterval(timer);
            observer?.disconnect();
            document.removeEventListener('visibilitychange', reset);
            interruptions.forEach(name => element.removeEventListener(name, reset, true));
        });
    }, { flush: 'post', immediate: true });
}
