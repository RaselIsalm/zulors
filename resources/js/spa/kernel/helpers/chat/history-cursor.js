export function cachePagination(messages, pagination, maximum = 100) {
    const saved = messages.filter(item => !String(item.id).startsWith('local-'));
    const retained = saved.slice(-maximum);
    if (saved.length <= maximum) return { ...pagination, isLoadingOlder: false };
    return { ...pagination, isLoadingOlder: false, hasMore: true, nextBeforeId: retained[0]?.id || null };
}

export function newestVisibleMessage(messages, root = globalThis.document) {
    if (!root || root.visibilityState === 'hidden' || root.hasFocus?.() === false) return null;
    const ids = new Set(messages.filter(item => !String(item.id).startsWith('local-')).map(item => String(item.id)));
    let latest = null;
    for (const node of root.querySelectorAll('[data-chat-message-id]')) {
        const id = node.dataset.chatMessageId;
        if (!ids.has(id)) continue;
        let parent = node.parentElement;
        while (parent && !/(auto|scroll)/.test(globalThis.getComputedStyle(parent).overflowY)) parent = parent.parentElement;
        const viewport = parent?.getBoundingClientRect() || { top: 0, bottom: globalThis.innerHeight };
        const rect = node.getBoundingClientRect();
        const shown = Math.min(rect.bottom, viewport.bottom) - Math.max(rect.top, viewport.top);
        if (shown >= Math.min(rect.height * 0.6, 120) && shown > 0 && Number(id) > Number(latest || 0)) latest = Number(id);
    }
    return latest;
}

export function normalizeHistoryPagination(page = {}) {
    return { ...page, hasMore: Boolean(page.has_more ?? page.hasMore),
        nextBeforeId: page.next_before_id ?? page.nextBeforeId ?? null,
        hasMoreNewer: Boolean(page.has_more_newer ?? page.hasMoreNewer),
        isLoadingOlder: false };
}
