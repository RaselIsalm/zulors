import {preserveNewerEngagement} from '@/kernel/services/post-engagement/state.js';
import { inject, onMounted, onUnmounted, reactive, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
import {
    currentFeedViewerKey,
    evictFeedSnapshot,
    isAuthCachePurgeError,
    readFeedSnapshotSync,
    writeFeedSnapshot,
} from '@/kernel/services/cache/feed-cache.js';
import { PROFILE_POST_PAGE_SIZE, profileFeedCacheKey } from '@/kernel/services/cache/profile-feed-cache.js';
import { useInfiniteScroll } from '@/kernel/vue/composables/infinite-scroll/index.js';
import { useInstantRevalidation } from '@/kernel/vue/composables/instant-revalidation/index.js';
import { useDeletePost } from '@/kernel/vue/composables/delete-post/index.js';
import { colibriEventBus } from '@/kernel/events/bus/index.js';
import BRD from '@/kernel/websockets/brd/index.js';
import { normalizeProfileUsername, isValidProfileUsername } from '@/kernel/support/profile-routing/index.js';

const uniquePosts = (posts = []) => {
    const seen = new Set();

    return posts.filter((post) => {
        const key = String(post?.id ?? post?.hash_id ?? '');
        if(!key || seen.has(key)) return false;
        seen.add(key);
        return true;
    });
};

export function useProfileTimeline(props, platform) {
    const route = useRoute();
    const profileData = inject('profileData', ref({}));
    const { postDeleter } = useDeletePost();
    const profilePosts = ref([]);
    const state = reactive({
        noMoreContent: false,
        isLoading: true,
        isLoadingContent: false,
        error: false,
        loadMoreError: false,
    });
    const getProfilePostKey = (postData, index) => postData?.hash_id || postData?.id || index;
    let realtimeChannel = null;
    let requestId = 0;
    let activeRequest = null;
    let activeScope = '';

    const getUsername = () => normalizeProfileUsername(route.params.id);
    const getScope = () => `${getUsername()}:${props.contentType}`;
    const getCacheKey = (username = getUsername(), contentType = props.contentType) => {
        return profileFeedCacheKey(platform, username, contentType);
    };

    const saveFirstPageSnapshot = (username, contentType, posts) => {
        writeFeedSnapshot(currentFeedViewerKey(), getCacheKey(username, contentType), {
            posts: posts.slice(0, PROFILE_POST_PAGE_SIZE),
        }).catch(() => {});
    };

    const cancelActiveRequest = () => {
        requestId++;
        activeRequest?.abort();
        activeRequest = null;
        state.isLoadingContent = false;
    };

    const fetchPosts = async ({ reset = false, retry = false } = {}) => {
        const username = getUsername();
        const contentType = props.contentType;
        const scope = `${username}:${contentType}`;
        const viewerKey = currentFeedViewerKey();

        if(!isValidProfileUsername(username) || state.isLoadingContent || activeScope !== scope) return;
        if(!reset && (state.noMoreContent || (state.loadMoreError && !retry))) return;

        const cursorId = reset ? 0 : profilePosts.value.at(-1)?.id || 0;
        const currentRequestId = ++requestId;
        const request = new AbortController();
        activeRequest = request;
        state.isLoadingContent = true;
        state.loadMoreError = false;
        if(reset) state.error = false;

        try {
            const response = await colibriAPI().userProfile().params({
                username,
                filter: {
                    type: contentType,
                    cursor: cursorId,
                },
            }).withSignal(request.signal).withTimeout(12000).getFrom('profile/posts');

            if(currentRequestId !== requestId || scope !== getScope() || viewerKey !== currentFeedViewerKey()) return;

            const content = Array.isArray(response?.data?.data) ? response.data.data : [];
            if(reset) {
                profilePosts.value = content;
                state.noMoreContent = content.length < PROFILE_POST_PAGE_SIZE;
                saveFirstPageSnapshot(username, contentType, content);
            }
            else {
                profilePosts.value = uniquePosts(profilePosts.value.concat(content));
                state.noMoreContent = content.length < PROFILE_POST_PAGE_SIZE;
                saveFirstPageSnapshot(username, contentType, profilePosts.value);
            }

            state.error = false;
            state.loadMoreError = false;
        }
        catch(error) {
            if(request.signal.aborted || currentRequestId !== requestId) return;

            if(isAuthCachePurgeError(error)) {
                await evictFeedSnapshot(viewerKey, getCacheKey(username, contentType));
                if(currentRequestId !== requestId || scope !== getScope()) return;
                if(scope === getScope()) {
                    profilePosts.value = [];
                    state.noMoreContent = true;
                }
            }

            if(reset) state.error = true;
            else state.loadMoreError = true;
        }
        finally {
            if(currentRequestId === requestId) {
                activeRequest = null;
                state.isLoadingContent = false;
                state.isLoading = false;
            }
        }
    };

    const loadCurrentProfile = () => {
        const username = getUsername();
        const contentType = props.contentType;
        const scope = `${username}:${contentType}`;

        cancelActiveRequest();
        activeScope = scope;
        state.error = false;
        state.loadMoreError = false;
        state.noMoreContent = false;

        if(!isValidProfileUsername(username)) {
            profilePosts.value = [];
            state.isLoading = false;
            state.noMoreContent = true;
            return;
        }

        const snapshot = readFeedSnapshotSync(currentFeedViewerKey(), getCacheKey(username, contentType));
        profilePosts.value = snapshot.posts;
        state.isLoading = snapshot.posts.length === 0;
        state.noMoreContent = snapshot.posts.length < PROFILE_POST_PAGE_SIZE;

        fetchPosts({ reset: true });
    };

    const retryFirstPage = () => fetchPosts({ reset: true, retry: true });
    const retryLoadMore = () => fetchPosts({ retry: true });

    const handlePostCreated = (event) => {
        if(event?.data?.user_id == profileData.value?.id) {
            fetchPosts({ reset: true });
        }
    };

    const setupRealtimeProfileUpdates = () => {
        if(window.ColibriBRD && !realtimeChannel) {
            realtimeChannel = window.ColibriBRD.channel(BRD.getChannel('PUBLIC_TIMELINE'));
            realtimeChannel.listen(BRD.getEvent('TIMELINE_POST_CREATED'), handlePostCreated);
        }
    };

    const handlePostUpdated = (postData) => {
        const postIndex = profilePosts.value.findIndex((item) => item.id == postData.id);
        if(postIndex === -1) return;

        profilePosts.value.splice(postIndex, 1, preserveNewerEngagement(profilePosts.value[postIndex],postData));
        saveFirstPageSnapshot(getUsername(), props.contentType, profilePosts.value);
    };

    const handleDeletePost = (postData) => {
        postDeleter(postData, (postId) => {
            const postIndex = profilePosts.value.findIndex((item) => item.id == postId);
            if(postIndex === -1) return;

            const deletedPost = profilePosts.value[postIndex];
            profilePosts.value.splice(postIndex, 1);
            saveFirstPageSnapshot(getUsername(), props.contentType, profilePosts.value);

            return () => {
                if(!profilePosts.value.some((item) => item.id == postId)) {
                    profilePosts.value.splice(Math.min(postIndex, profilePosts.value.length), 0, deletedPost);
                    saveFirstPageSnapshot(getUsername(), props.contentType, profilePosts.value);
                }
            };
        });
    };

    useInfiniteScroll({
        callback: () => {
            if(!state.loadMoreError) return fetchPosts();
        },
    });

    useInstantRevalidation(() => fetchPosts({ reset: true }), { minDelay: 2000 });

    onMounted(() => {
        colibriEventBus.on('timeline:post-updated', handlePostUpdated);
        setupRealtimeProfileUpdates();
        loadCurrentProfile();
    });

    watch(() => `${normalizeProfileUsername(route.params.id)}:${props.contentType}`, () => {
        loadCurrentProfile();
    });

    onUnmounted(() => {
        cancelActiveRequest();
        colibriEventBus.off('timeline:post-updated', handlePostUpdated);
        if(realtimeChannel) realtimeChannel.stopListening(BRD.getEvent('TIMELINE_POST_CREATED'));
    });

    return {
        state,
        profilePosts,
        getProfilePostKey,
        handleDeletePost,
        retryFirstPage,
        retryLoadMore,
    };
}
