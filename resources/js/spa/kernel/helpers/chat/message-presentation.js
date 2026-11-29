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
        hour: 'numeric',
        minute: '2-digit',
    }).format(date).toUpperCase();
};

export const messageDateGroup = (messageData) => {
    return messageData?.date?.generic || messageData?.date?.date || messageData?.date?.iso || '';
};

export const hasMessageMediaSurface = (messageData) => {
    const media = messageData?.relations?.media;

    return Boolean(media && !Array.isArray(media) && Object.keys(media).length);
};

export const hasMessageTextSurface = (messageData) => {
    const linkSnapshot = messageData?.relations?.link_snapshot;
    const isSharedMedia = Boolean(linkSnapshot?.metadata?.media_kind || linkSnapshot?.metadata?.entity === 'shared_media');

    return Boolean(
        messageData?.content
        || messageData?.has_parent
        || (linkSnapshot && !isSharedMedia)
        || messageData?.type === 'location'
        || messageData?.meta?.forwarded_from?.user
    );
};

export const isMediaOnlyMessage = (messageData) => {
    return hasMessageMediaSurface(messageData) && !hasMessageTextSurface(messageData);
};

