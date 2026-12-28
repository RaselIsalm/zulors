const toDate = (value) => {
    const date = value instanceof Date ? value : new Date(value || '');

    return Number.isNaN(date.getTime()) ? null : date;
};

const getDateFormatter = (options) => {
    return new Intl.DateTimeFormat(undefined, options);
};

export const formatMessageTime = (value) => {
    const date = toDate(value);

    if(! date) {
        return '';
    }

    return getDateFormatter({
        hour: 'numeric',
        minute: '2-digit',
    }).format(date);
};

export const formatMessageDateTime = (value) => {
    const date = toDate(value);

    if(! date) {
        return '';
    }

    return getDateFormatter({
        dateStyle: 'medium',
        timeStyle: 'short',
    }).format(date);
};

export const formatMessageDateSeparator = (value) => {
    const date = toDate(value);

    if(! date) {
        return '';
    }

    const today = new Date();
    const startOfToday = new Date(today.getFullYear(), today.getMonth(), today.getDate());
    const startOfDate = new Date(date.getFullYear(), date.getMonth(), date.getDate());
    const dayDifference = Math.round((startOfToday - startOfDate) / 86400000);

    if(dayDifference === 0) {
        return 'Today';
    }

    if(dayDifference === 1) {
        return 'Yesterday';
    }

    return getDateFormatter({
        month: 'short',
        day: 'numeric',
        year: 'numeric',
    }).format(date).toUpperCase();
};

export const messageDateGroup = (messageData) => {
    const date = toDate(messageData?.date?.iso);
    if (date) return [date.getFullYear(), date.getMonth() + 1, date.getDate()].join('-');
    return messageData?.date?.generic || messageData?.date?.date || messageData?.date?.iso || '';
};

export const hasMessageDateSeparator = (messages, index) => {
    return index === 0 || messageDateGroup(messages?.[index - 1]) !== messageDateGroup(messages?.[index]);
};

export const isMessageCompacted = (messages, index) => {
    return index > 0
        && !hasMessageDateSeparator(messages, index)
        && messages?.[index - 1]?.user_id === messages?.[index]?.user_id;
};

export const isSharedMediaSnapshot = (snapshot) => {
    const metadata = snapshot?.metadata || {};
    const mediaKind = String(metadata.media_kind || metadata.entity || '').toLowerCase();

    return metadata.entity === 'shared_media'
        || ['post', 'reel', 'ig_post', 'ig_reel'].includes(mediaKind)
        || (metadata.platform === 'instagram' && Boolean(mediaKind));
};

export const hasMessageMediaSurface = (messageData) => {
    const media = messageData?.relations?.media;
    const linkSnapshot = messageData?.relations?.link_snapshot;

    return Boolean(
        (media && !Array.isArray(media) && Object.keys(media).length)
        || isSharedMediaSnapshot(linkSnapshot)
    );
};

export const hasMessageTextSurface = (messageData) => {
    const linkSnapshot = messageData?.relations?.link_snapshot;

    return Boolean(
        messageData?.content
        || messageData?.has_parent
        || (linkSnapshot && !isSharedMediaSnapshot(linkSnapshot))
        || messageData?.type === 'location'
        || messageData?.meta?.forwarded_from?.user
    );
};

export const isMediaOnlyMessage = (messageData) => {
    return hasMessageMediaSurface(messageData) && !hasMessageTextSurface(messageData);
};

