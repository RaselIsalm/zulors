export function canOpenStory(story) {
    if (!story || story.type !== 'story' || story.can_open !== true) return false;
    if (typeof story.story_uuid !== 'string' || !/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i.test(story.story_uuid)) return false;
    if (!story.expires_at) return true;
    const expiresAt = Date.parse(story.expires_at);
    return Number.isFinite(expiresAt) && expiresAt > Date.now();
}
