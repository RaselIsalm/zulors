export const messageClientUid = message => message?.meta?.client_uid
    || message?.meta?.local_outgoing?.client_uid
    || message?.client_uid
    || null;

let clientMessageOrder = 0;

export function nextClientMessageOrder() {
    const now = Date.now() * 1000;
    clientMessageOrder = Math.max(clientMessageOrder + 1, now);

    return clientMessageOrder;
}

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

export function isPendingMediaMessage(message) {
    return Boolean(
        (message?.meta?.local_outgoing?.pending && message?.meta?.local_outgoing?.media)
        || (message?.meta?.local_audio?.pending && message?.type === 'audio')
    );
}

export function inheritMessageOrder(previous, next) {
    const previousOrder = previous?.meta?.message_order;

    if(previousOrder == null || next?.meta?.message_order != null) {
        return next;
    }

    return {
        ...next,
        meta: {
            ...(next.meta || {}),
            message_order: previousOrder,
        },
    };
}

export function movePendingMediaToEnd(messages = []) {
    const settled = [];
    const pending = [];

    for(const message of messages) {
        (isPendingMediaMessage(message) ? pending : settled).push(message);
    }

    return settled.concat(pending);
}

function messageSortValue(message) {
    const explicitOrder = Number(message?.meta?.message_order);

    if(Number.isFinite(explicitOrder)) {
        return explicitOrder;
    }

    const timestamp = Date.parse(message?.date?.iso || message?.created_at || '');

    return Number.isFinite(timestamp) ? timestamp * 1000 : null;
}

function compareMessages(first, second) {
    const firstPendingMedia = isPendingMediaMessage(first);
    const secondPendingMedia = isPendingMediaMessage(second);

    // An upload that is still being sent must remain visible after every
    // newer text message. This keeps its sending state at the bottom of the
    // conversation instead of letting a later refresh move it upward.
    if(firstPendingMedia !== secondPendingMedia) {
        return firstPendingMedia ? 1 : -1;
    }

    const firstOrder = messageSortValue(first);
    const secondOrder = messageSortValue(second);

    if(firstOrder != null && secondOrder != null && (first?.meta?.message_order != null || second?.meta?.message_order != null)) {
        return firstOrder - secondOrder;
    }

    const firstId = Number(first.id);
    const secondId = Number(second.id);
    if (Number.isFinite(firstId) && Number.isFinite(secondId)) return firstId - secondId;
    return (firstOrder ?? 0) - (secondOrder ?? 0);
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
        const nextMessage = inheritMessageOrder(previous, message);
        if (!isLocalMessage(nextMessage) && isLocalMessage(previous)) revokeOptimisticMedia(previous);
        merged[index] = nextMessage;
    }
    return merged.sort(compareMessages);
}
