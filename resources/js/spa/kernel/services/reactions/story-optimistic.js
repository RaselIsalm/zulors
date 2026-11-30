const DEFAULT_STORY_REACTION_ID = '2764-fe0f';

function reactionImageUrl(unifiedId) {
    if(! unifiedId) {
        return '';
    }

    if(typeof embedder !== 'function') {
        return '';
    }

    return `${embedder('links.assets.emoji').replace(/\/$/, '')}/${unifiedId}.png`;
}

function copyReactionState(frameData) {
    return {
        likes_count: frameData.likes_count ? { ...frameData.likes_count } : null,
        reactions_count: frameData.reactions_count ? { ...frameData.reactions_count } : null,
        reactions_summary: (frameData.reactions_summary || []).map((item) => ({ ...item })),
        activity: frameData.activity ? { ...frameData.activity } : {}
    };
}

function setCount(count) {
    return {
        raw: count,
        formatted: count
    };
}

function applyOptimisticStoryReaction(frameData, unifiedId = DEFAULT_STORY_REACTION_ID) {
    const previousState = copyReactionState(frameData);
    const currentId = frameData.activity?.reaction_unified_id || null;
    const nextId = currentId === unifiedId ? null : unifiedId;
    const summary = (frameData.reactions_summary || []).map((item) => ({ ...item }));

    const decrement = (reactionId) => {
        const item = summary.find((reaction) => reaction.unified_id === reactionId);

        if(! item) {
            return;
        }

        item.total = Math.max(0, Number(item.total || 0) - 1);
        item.has_reacted = false;
    };

    if(currentId) {
        decrement(currentId);
    }

    if(nextId) {
        const item = summary.find((reaction) => reaction.unified_id === nextId);

        if(item) {
            item.total = Number(item.total || 0) + 1;
            item.has_reacted = true;
        }
        else {
            summary.push({
                unified_id: nextId,
                image_url: reactionImageUrl(nextId),
                total: 1,
                has_reacted: true
            });
        }
    }

    frameData.reactions_summary = summary
        .filter((item) => Number(item.total || 0) > 0)
        .sort((left, right) => Number(right.total || 0) - Number(left.total || 0));

    const reactionTotal = frameData.reactions_summary.reduce((total, item) => {
        return total + Number(item.total || 0);
    }, 0);
    const likeTotal = frameData.reactions_summary.find((item) => item.unified_id === DEFAULT_STORY_REACTION_ID)?.total || 0;

    frameData.likes_count = setCount(likeTotal);
    frameData.reactions_count = setCount(reactionTotal);
    frameData.activity = {
        ...frameData.activity,
        has_liked: nextId === DEFAULT_STORY_REACTION_ID,
        has_reacted: Boolean(nextId),
        reaction_unified_id: nextId,
        reaction_image_url: nextId ? reactionImageUrl(nextId) : null
    };

    return () => {
        frameData.likes_count = previousState.likes_count;
        frameData.reactions_count = previousState.reactions_count;
        frameData.reactions_summary = previousState.reactions_summary;
        frameData.activity = previousState.activity;
    };
}

export { applyOptimisticStoryReaction, reactionImageUrl };
