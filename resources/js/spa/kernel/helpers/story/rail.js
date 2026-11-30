const toTimestamp = function(value) {
    if(! value) {
        return null;
    }

    const timestamp = Date.parse(value);

    return Number.isFinite(timestamp) ? timestamp : null;
};

export const storyIsExpired = function(storyItem, now = Date.now()) {
    const expiresAt = toTimestamp(storyItem?.expires_at);

    return expiresAt !== null && expiresAt <= now;
};

export const storyHasActiveStory = function(storyItem, now = Date.now()) {
    if(! storyItem || storyItem.type !== 'story' || storyItem.status === 'processing' || storyItem.can_open === false) {
        return false;
    }

    if(storyItem.has_active_story === false || storyIsExpired(storyItem, now)) {
        return false;
    }

    return storyItem.has_active_story === true || storyItem.status === 'active' || storyItem.can_open === true;
};

export const nextStoryExpiry = function(items, now = Date.now()) {
    return (items || []).reduce((nextExpiry, storyItem) => {
        if(! storyHasActiveStory(storyItem, now)) {
            return nextExpiry;
        }

        const expiresAt = toTimestamp(storyItem.expires_at);

        return expiresAt !== null && expiresAt < nextExpiry ? expiresAt : nextExpiry;
    }, Number.POSITIVE_INFINITY) === Number.POSITIVE_INFINITY
        ? null
        : (items || []).reduce((nextExpiry, storyItem) => {
            const expiresAt = toTimestamp(storyItem?.expires_at);

            if(! storyHasActiveStory(storyItem, now) || expiresAt === null) {
                return nextExpiry;
            }

            return Math.min(nextExpiry, expiresAt);
        }, Number.POSITIVE_INFINITY);
};
