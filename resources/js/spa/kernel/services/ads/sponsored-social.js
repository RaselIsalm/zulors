import { colibriAPI } from '@/kernel/services/api-client/native/index.js';

// Native post actions keep their original engagement and also attribute the action to the campaign.
export function recordSponsoredSocialEvent(adData, placement, eventType) {
    if(!adData?.id || !adData?.delivery_id) return;
    colibriAPI().ads().params({ placement }).with({
        event_type: eventType,
        event_id: globalThis.crypto?.randomUUID?.(),
        delivery_id: adData.delivery_id
    }).sendTo(`event/${adData.id}`).catch(() => {});
}

export async function shareSponsoredAd(adData, placement) {
    if (!adData?.share_url) return false;

    try {
        if (navigator.share) {
            recordSponsoredSocialEvent(adData, placement, 'share_sheet_opened');
            await navigator.share({ url: adData.share_url });
        } else if (navigator.clipboard) {
            await navigator.clipboard.writeText(adData.share_url);
            recordSponsoredSocialEvent(adData, placement, 'link_copy');
            return false;
        } else {
            return false;
        }
    } catch (_) {
        return false;
    }

    recordSponsoredSocialEvent(adData, placement, 'share');
    return true;
}
