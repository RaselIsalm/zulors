export async function listenForCampaignStatus(channel, callback) {
    const element = document.querySelector('meta[name="campaign-realtime"]');
    if (!element || !channel) return;

    window.__zulorsRealtime ??= { reverb: JSON.parse(element.content) };
    const { ensureRealtimeConnection } = await import('../spa/kernel/websockets/index.js');
    ensureRealtimeConnection()?.private(channel).listen('.campaign.status.changed', callback);
}
