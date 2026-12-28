import { isLocalMessage, mergeMessageLists } from './message-identity.js';

// A page is authoritative only for its covered interval and for rows that were
// already known when its request began. Later realtime changes always win.
export function reconcileHistoryWindow(existing, incoming, { knownIds, changes = {}, version = 0, beforeId = null, replace = false, hasMore = true } = {}) {
    const ids = new Set(incoming.map(message => String(message.id)));
    const minimum = hasMore && incoming.length ? Math.min(...incoming.map(message => Number(message.id))) : 0;
    const maximum = beforeId ? Number(beforeId) - 1 : Infinity;
    const known = knownIds || new Set(existing.filter(message => !isLocalMessage(message)).map(message => String(message.id)));
    const newer = id => Number(changes[String(id)] || 0) > version;
    const retained = existing.filter(message => {
        if (isLocalMessage(message)) return true;
        if (replace) return ids.has(String(message.id)) && newer(message.id);
        if (newer(message.id) || !known.has(String(message.id))) return true;
        return ids.has(String(message.id)) || Number(message.id) < minimum || Number(message.id) > maximum;
    });
    return mergeMessageLists(retained, incoming.filter(message => !newer(message.id)));
}
