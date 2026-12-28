import { onMounted, onUnmounted } from 'vue';
import { colibriEventBus } from '@/kernel/events/bus/index.js';

const eventName = 'timeline:post-engagement-updated';

export function publishPostEngagement(post, change) {
    colibriEventBus.emit(eventName, { postId: post.id, change });
}

export function usePostEngagementSync(postData) {
    function update({ postId, change }) {
        const post = postData.value;
        if (post?.id !== postId) return;

        const { reactions, bookmarked, bookmarks_count, ...counts } = change;
        if (reactions !== undefined) post.relations.reactions = reactions;
        if (bookmarked !== undefined) post.meta.activity.bookmarked = bookmarked;
        if (bookmarks_count !== undefined) post.bookmarks_count = bookmarks_count;
        Object.assign(post, counts);
    }

    onMounted(() => colibriEventBus.on(eventName, update));
    onUnmounted(() => colibriEventBus.off(eventName, update));
}
