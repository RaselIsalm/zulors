<template>
    <SidedContentLayout>
        <template v-slot:content>
            <TimelineContainer>
                <ExploreTabs></ExploreTabs>
                <Border></Border>

                <div class="p-4">
                    <SearchBar v-model.lazy="postSearchQuery" v-bind:placeholder="$t('labels.search')"></SearchBar>
                    <button type="button" v-on:click="refreshExplore" v-bind:disabled="state.isRefreshing" class="ml-auto mt-2 block rounded-full px-3 py-1 text-par-s text-lab-sc hover:bg-fill-tr disabled:opacity-50" aria-label="Refresh Explore posts">{{ state.isRefreshing ? 'Refreshing…' : 'Refresh' }}</button>
                </div>
                <Border></Border>

                <div class="block" v-if="state.isLoading">
                    <TimelinePublicationSkeleton v-for="i in 3" v-bind:key="i"></TimelinePublicationSkeleton>
                </div>
                <div class="block" v-else>
                    <FeedUpdate v-if="newPosts.length" v-bind:posts="newPosts" v-on:click="applyNewPosts"></FeedUpdate>
                    <div v-if="state.isSearchLoading">
                        <TimelinePublicationSkeleton v-for="i in 3" v-bind:key="i"></TimelinePublicationSkeleton>
                    </div>
                    <div v-else-if="posts.length">
                        <TimelinePublication v-for="(postData, index) in posts" v-bind:key="postData.id" v-bind:postData="postData" v-bind:feedSessionId="feedSessionId" v-bind:feedType="feedType" v-bind:position="index + 1" source="explore_posts" v-bind:refreshReason="refreshReason"></TimelinePublication>
                    </div>
                    <div v-else>
                        <FluidEmptyState v-bind:text="$t('empty_state.empty')"></FluidEmptyState>
                    </div>

                    <div v-if="state.isLoadingContent">
                        <Border></Border>
                        <div class="flex justify-center my-4">
                            <div class="colibri-primary-animation"></div>
                        </div>
                    </div>
                </div>
            </TimelineContainer>
        </template>
        <template v-slot:sidebar>
            <FollowRecommendationList></FollowRecommendationList>

            <AdGridItem></AdGridItem>
        </template>
    </SidedContentLayout>

    <Teleport to="body">
        <ScrollTopButton></ScrollTopButton>
    </Teleport>
</template>

<script>
    import { defineComponent, reactive, computed, onMounted, onUnmounted, ref, watch } from 'vue';
    import { useExplorePostsStore } from '@D/store/explore/posts.store.js';
    import { useInfiniteScroll } from '@/kernel/vue/composables/infinite-scroll/index.js';
    import { useInstantRevalidation } from '@/kernel/vue/composables/instant-revalidation/index.js';
    import BRD from '@/kernel/websockets/brd/index.js';

    import SidedContentLayout from '@D/components/layout/SidedContentLayout.vue';
    import TimelineContainer from '@D/components/layout/TimelineContainer.vue';
    import FollowRecommendationList from '@D/components/recommend/follow/list/FollowRecommendationList.vue';
    import AdGridItem from '@D/components/ads/AdGridItem.vue';
    import TimelinePublication from '@D/components/timeline/feed/TimelinePublication.vue';
    import TimelinePublicationSkeleton from '@D/components/timeline/feed/TimelinePublicationSkeleton.vue';
    import FluidEmptyState from '@D/components/page-states/empty/FluidEmptyState.vue';
    import ScrollTopButton from '@D/components/inter-ui/buttons/ScrollTopButton.vue';
    import FeedUpdate from '@D/components/timeline/update/FeedUpdate.vue';
    import SearchBar from '@D/components/general/search/SearchBar.vue';
    import ExploreTabs from '@D/views/explore/parts/ExploreTabs.vue';

    export default defineComponent({
        setup: function() {
            const postSearchQuery = ref('');

			const state = reactive({
				isLoading: true,
                isLoadingContent: false,
                noMoreContent: false,
                isUpdating: false,
                isRefreshing: false,
                isSearchLoading: false
			});

            let updateIntervalId = null;
            let realtimeChannel = null;
            const explorePostsStore = useExplorePostsStore();
            const newPosts = computed(() => {
                return explorePostsStore.update;
            });

            const posts = computed(() => {
				return explorePostsStore.posts;
			});

            const feedSessionId = computed(() => {
                return explorePostsStore.feedSessionId;
            });

            const feedType = computed(() => {
                return explorePostsStore.feedType;
            });

            const refreshReason = computed(() => {
                return explorePostsStore.refreshReason;
            });

            const isSearchActive = computed(() => {
                return postSearchQuery.value.trim().length > 0;
            });

            const refreshLatestFeed = async () => {
                if(state.isUpdating || isSearchActive.value) {
                    return;
                }

                state.isUpdating = true;

                try {
                    await explorePostsStore.updateFeed();

                } catch (error) {
                    console.log(error);
                } finally {
                    state.isUpdating = false;
                }
            };

            const refreshExplore = async () => {
                if(state.isRefreshing) return;
                state.isRefreshing = true;
                try {
                    await explorePostsStore.refreshFirstPage({ refreshReason: 'manual' });
                }
                finally {
                    state.isRefreshing = false;
                }
            };

            const setupFeedUpdateInterval = () => {
                if(! updateIntervalId) {
                    updateIntervalId = setInterval(refreshLatestFeed, (30 * 1000));
                }
            };

            const setupRealtimeFeedUpdates = () => {
                if(window.ColibriBRD && ! realtimeChannel) {
                    const channelName = BRD.getChannel('PUBLIC_TIMELINE');

                    realtimeChannel = window.ColibriBRD.channel(channelName);
                    realtimeChannel.listen(BRD.getEvent('TIMELINE_POST_CREATED'), refreshLatestFeed);
                }
            };

            useInstantRevalidation(refreshLatestFeed, {
                minDelay: 2000
            });

            useInfiniteScroll({
                callback: async () => {
                    if(! state.isLoadingContent && ! state.noMoreContent && posts.value.length) {
                        state.isLoadingContent = true;

                        explorePostsStore.filter.page += 1;

                        state.noMoreContent = (! await explorePostsStore.loadMorePosts());

                        state.isLoadingContent = false;
                    }
                }
            });

            const applyFilters = async () => {
                explorePostsStore.filter.page = 1;
                explorePostsStore.update = [];
                explorePostsStore.startFeedSession(isSearchActive.value ? 'search' : 'refresh');
                state.noMoreContent = false;
                state.isSearchLoading = ! explorePostsStore.hydrateCachedFirstPage(postSearchQuery.value);

                explorePostsStore.fetchPosts().finally(() => {
                    state.isSearchLoading = false;
                });
            };

            onMounted(async() => {
                // Reset filter on mount.
                // Because there can be a filter applied from the previous visits.

                explorePostsStore.resetFilter();
                state.isLoading = true;

                await explorePostsStore.refreshFirstPage({
                    refreshReason: 'open'
                });
                state.isLoading = false;

                setupFeedUpdateInterval();
                setupRealtimeFeedUpdates();
            });

            watch(postSearchQuery, () => {
                explorePostsStore.filter.query = postSearchQuery.value;

                debounce(async () => {
                    await applyFilters();
                }, 500);
            });

            onUnmounted(() => {
                if(updateIntervalId) {
                    clearInterval(updateIntervalId);
                }

                if(realtimeChannel) {
                    realtimeChannel.stopListening(BRD.getEvent('TIMELINE_POST_CREATED'));
                }
            });

            return {
                state: state,
				posts: posts,
                feedSessionId: feedSessionId,
                feedType: feedType,
                refreshReason: refreshReason,
                postSearchQuery: postSearchQuery,
                newPosts: newPosts,
                refreshExplore: refreshExplore,
                applyNewPosts: () => {
                    window.scrollTo({ top: 0, behavior: 'smooth' });
                    explorePostsStore.applyUpdate();
                }
            };
        },
        components: {
            SidedContentLayout: SidedContentLayout,
            TimelineContainer: TimelineContainer,
            FollowRecommendationList: FollowRecommendationList,
            AdGridItem: AdGridItem,
            TimelinePublication: TimelinePublication,
            FluidEmptyState: FluidEmptyState,
            TimelinePublicationSkeleton: TimelinePublicationSkeleton,
            ScrollTopButton: ScrollTopButton,
            FeedUpdate: FeedUpdate,
            SearchBar: SearchBar,
            ExploreTabs: ExploreTabs
        }
    });
</script>
