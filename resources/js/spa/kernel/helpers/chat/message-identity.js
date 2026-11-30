export const messageClientUid = message => message?.meta?.client_uid
    || message?.meta?.local_outgoing?.client_uid
    || message?.client_uid
    || null;

export const isLocalMessage = message => String(message?.id || '').startsWith('local-');

export function findMatchingMessageIndex(messages, incoming) {
    const id = incoming?.id;
    const uid = messageClientUid(incoming);
    return messages.findIndex(message =>
        (id != null && message?.id == id)
        || (uid && messageClientUid(message) === uid)
    );
}

export function revokeOptimisticMedia(message) {
    if (!message?.meta?.local_outgoing?.media) return;
    const media = message.relations?.media;
    const urls = new Set([media?.source_url, media?.preview_url]);
    urls.forEach(url => {
        if (typeof url === 'string' && url.startsWith('blob:')) URL.revokeObjectURL(url);
    });
}

function compareMessages(first, second) {
    const firstId = Number(first.id);
    const secondId = Number(second.id);
    if (Number.isFinite(firstId) && Number.isFinite(secondId)) return firstId - secondId;
    const firstTime = Date.parse(first.date?.iso || first.created_at || '');
    const secondTime = Date.parse(second.date?.iso || second.created_at || '');
    return (Number.isFinite(firstTime) ? firstTime : 0) - (Number.isFinite(secondTime) ? secondTime : 0);
}

export function mergeMessageLists(current = [], incoming = []) {
    const merged = [];
    for (const message of [...current, ...incoming]) {
        const index = findMatchingMessageIndex(merged, message);
        if (index === -1) {
            if (message?.id != null) merged.push(message);
            continue;
        }
        const previous = merged[index];
        // A late cache or websocket copy must never restore a temporary bubble.
        if (isLocalMessage(message) && !isLocalMessage(previous)) continue;
        if (!isLocalMessage(message) && isLocalMessage(previous)) revokeOptimisticMedia(previous);
        merged[index] = message;
    }
    return merged.sort(compareMessages);
}
