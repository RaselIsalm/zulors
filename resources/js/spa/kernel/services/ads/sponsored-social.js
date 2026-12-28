import { colibriAPI } from '@/kernel/services/api-client/native/index.js';

// Native post actions keep their original engagement and also attribute the action to the campaign.
export function recordSponsoredSocialEvent(adData, placement, eventType, durable = false) {
    if(durable) return;
    if(adData?.engagement_post?.meta?.post_engagement?.mutations || adData?.source_post?.meta?.post_engagement?.mutations) return;
    if(!adData?.id || !adData?.delivery_id) return;
    colibriAPI().ads().params({ placement }).with({
        event_type: eventType,
        event_id: globalThis.crypto?.randomUUID?.(),
        delivery_id: adData.delivery_id
    }).sendTo(`event/${adData.id}`).catch(() => {});
}
