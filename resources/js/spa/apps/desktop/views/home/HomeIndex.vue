<template>
    <div v-if="state.isLoading" class="zulors-boot-shell zulors-boot-shell--desktop zulors-route-loader" role="status" aria-label="Loading Zulors">
        <span class="zulors-boot-corner zulors-boot-corner--left">{{ $t('labels.hi_there') }}</span>
        <span class="zulors-boot-corner zulors-boot-corner--right">{{ $t('labels.one_moment') }}...</span>
        <img v-bind:src="$embedder('assets.logos.url')" alt="Logo" class="zulors-boot-logo">
    </div>

    <SidedContentLayout v-else>
        <template v-slot:content>
            <TimelineContainer>
                <HomeHeader></HomeHeader>
                <div class="flex justify-end px-4 py-2">
                    <button type="button" v-on:click="refreshHomeManually" v-bind:disabled="state.isManualRefreshing" class="rounded-full px-3 py-1.5 text-par-s text-lab-sc hover:bg-fill-tr disabled:opacity-50" aria-label="Refresh Home feed">
                        {{ state.isManualRefreshing ? 'Refreshing…' : 'Refresh' }}
                    </button>
                </div>
                <PublicationOutbox @published="refreshPublishedMedia" />

                <div class="block">
                    <div class="px-4 pb-4 pt-2">
                        <StoriesFeed></StoriesFeed>
                    </div>
                    <Border></Border>
                    <div class="block">
                        <PublicationEditorTrigger></PublicationEditorTrigger>
                    </div>
                    <Border></Border>
                    <template v-if="globalPinnedPosts.length">
                        <TimelinePublication
                            v-for="pinnedPostData in globalPinnedPosts"
                            v-bind:postData="pinnedPostData"
                            v-bind:isPinned="true"
                            v-on:delete="handlePostDelete(pinnedPostData)"
                        v-bind:key="pinnedPostData.hash_id"></TimelinePublication>
                    </template>
                    <FeedUpdate v-if="timelineNewPosts.length" v-bind:posts="timelineNewPosts" v-on:click="applyTimelineUpdate"></FeedUpdate>
                    <div v-if="timelinePosts.length">
                        <VirtualizedPostList class="block" v-bind:items="timelinePosts" v-bind:getKey="getTimelinePostKey" v-bind:estimatedItemHeight="760">
                            <template v-slot:default="{ item: postData, index }">
                                <NativeSponsoredPost
                                    v-if="postData.type === 'ad'"
                                    v-bind:adData="postData.ad"
                                    v-on:hide="timelineStore.removePost(postData.id)"
                                ></NativeSponsoredPost>
                                <TimelinePublication
                                    v-else
                                    v-bind:postData="postData"
                                    v-bind:feedSessionId="timelineFeedSessionId"
                                    v-bind:feedType="timelineFeedType"
                                    v-bind:position="index + 1"
                                    v-bind:refreshReason="timelineRefreshReason"
                                    source="home"
                                    v-on:delete="handlePostDelete(postData)"
                                ></TimelinePublication>
                            </template>
                        </VirtualizedPostList>

                        <div v-if="state.isLoadingContent">
                            <div class="flex justify-center my-4">
                                <div class="colibri-primary-animation"></div>
                            </div>
                        </div>
                    </div>
                    <div v-else-if="state.isLoadingContent">
                        <TimelinePublicationSkeleton v-for="i in 3" v-bind:key="i"></TimelinePublicationSkeleton>
                    </div>
                    <div v-else>
                        <div class="block py-72">
                            <p class="text-lab-sc text-par-s text-center">
                                {{ $t('empty_state.home.posts') }}
                            </p>
                        </div>
                    </div>
                </div>
            </TimelineContainer>
        </template>

        <template v-slot:sidebar>
            <FollowRecommendationList></FollowRecommendationList>

        </template>
    </SidedContentLayout>
    <ScrollTopButton></ScrollTopButton>
</template>

<script>
    import { defineComponent, reactive, onMounted, computed, onUnmounted } from 'vue';
    import { useTimelineStore } from '@D/store/timeline/timeline.store.js';
    import { usePinsStore } from '@D/store/timeline/pins.store.js';
    import { useDeletePost } from '@/kernel/vue/composables/delete-post/index.js';
    import { useInfiniteScroll } from '@/kernel/vue/composables/infinite-scroll/index.js';
    import { useInstantRevalidation } from '@/kernel/vue/composables/instant-revalidation/index.js';
    import { homeScrollRefreshEvent, scrollWindowToTop } from '@/kernel/vue/composables/home-scroll-refresh/index.js';
    import { colibriEventBus } from '@/kernel/events/bus/index.js';
    import BRD from '@/kernel/websockets/brd/index.js';

    import StoriesFeed from '@D/components/stories/feed/StoriesFeed.vue';
    import { useStoriesStore } from '@D/store/stories/stories.store.js';
    import PublicationOutbox from '@/kernel/vue/components/media/publications/PublicationOutbox.vue';
    import TimelinePublication from '@D/components/timeline/feed/TimelinePublication.vue';
    import TimelinePublicationSkeleton from '@D/components/timeline/feed/TimelinePublicationSkeleton.vue';
    import VirtualizedPostList from '@/kernel/vue/components/lists/VirtualizedPostList.vue';
    import PublicationEditorTrigger from '@D/features/home/parts/PublicationEditorTrigger.vue';

    import TimelineContainer from '@D/components/layout/TimelineContainer.vue';
    import ScrollTopButton from '@D/components/inter-ui/buttons/ScrollTopButton.vue';
    import FollowRecommendationList from '@D/components/recommend/follow/list/FollowRecommendationList.vue';
    import NativeSponsoredPost from '@D/components/ads/NativeSponsoredPost.vue';
    import SidedContentLayout from '@D/components/layout/SidedContentLayout.vue';
    import HomeHeader from '@D/views/home/parts/HomeHeader.vue';
    import FeedUpdate from '@D/components/timeline/update/FeedUpdate.vue';

    const maxRouteLoaderMs = 120;
    const feedLoadTimeoutMs = 10000;

    const withFeedTimeout = (promise) => {
        let timeoutId = null;
        const timeout = new Promise((resolve) => {
            timeoutId = window.setTimeout(() => resolve(false), feedLoadTimeoutMs);
        });

        return Promise.race([promise.then(() => true), timeout]).finally(() => {
            if(timeoutId) {
                window.clearTimeout(timeoutId);
            }
        });
    };

    export default defineComponent({
        setup: function() {
            const state = reactive({
                isLoading: true,
                isLoadingContent: false,
                noMoreContent: false,
                isUpdating: false,
                isManualRefreshing: false,
                filter: {
                    page: 1
                }
            });

            let updateIntervalId = null;
            let realtimeChannel = null;
            let routeLoaderTimer = null;
            let isHomeTapRefreshing = false;
            const { postDeleter } = useDeletePost();
            const timelineStore = useTimelineStore();
            const pinsStore = usePinsStore();

            const timelineNewPosts = computed(() => {
                return timelineStore.update;
            });

            const timelinePosts = computed(() => {
                return timelineStore.posts;
            });

            const getTimelinePostKey = (postData, index) => postData?.type === 'ad'
                ? `ad:${postData.id}`
                : (postData?.hash_id || postData?.id || index);

            const timelineFeedSessionId = computed(() => {
                return timelineStore.feedSessionId;
            });

            const timelineFeedType = computed(() => {
                return timelineStore.feedType;
            });

            const timelineRefreshReason = computed(() => {
                return timelineStore.refreshReason;
            });

            const hydrateInstantTimeline = async () => {
                if(timelinePosts.value.length) {
                    return true;
                }

                if(timelineStore.hydrateBootFeed(
                    window.__zulorsBoot?.cachedBootstrap?.home_feed
                    ?? (window.__zulorsBoot?.isAuthenticated ? null : window.__zulorsBoot?.sharedFeed)
                    ?? null
                )) {
                    return true;
                }

                return await timelineStore.hydrateCachedFirstPage({
                    timeoutMs: maxRouteLoaderMs
                });
            };

            const globalPinnedPosts = computed(() => {
                return pinsStore.posts;
            });

            const refreshLatestFeed = async () => {
                if(state.isUpdating) {
                    return;
                }

                state.isUpdating = true;

                try {
                    await timelineStore.updateFeed();

                } catch (error) {
                    console.log(error);
                } finally {
                    state.isUpdating = false;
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

            const handleHomeScrollRefresh = async () => {
                if(isHomeTapRefreshing) {
                    return;
                }

                isHomeTapRefreshing = true;

                try {
                    await scrollWindowToTop();
                    await timelineStore.refreshFirstPage({
                        refreshReason: 'home_tap'
                    });
                    pinsStore.fetchGlobalPins();
                } catch (error) {
                    console.log(error);
                } finally {
                    isHomeTapRefreshing = false;
                }
            };

            const refreshHomeManually = async () => {
                if(state.isManualRefreshing) return;
                state.isManualRefreshing = true;
                try {
                    await timelineStore.refreshFirstPage({ refreshReason: 'manual' });
                    await scrollWindowToTop();
                    timelineStore.applyUpdate();
                }
                finally {
                    state.isManualRefreshing = false;
                }
            };

            onMounted(async () => {
                colibriEventBus.on(homeScrollRefreshEvent, handleHomeScrollRefresh);

                const hasInstantPosts = await hydrateInstantTimeline();

                state.isLoading = ! hasInstantPosts;

                if(state.isLoading) {
                    routeLoaderTimer = window.setTimeout(() => {
                        state.isLoading = false;
                        state.isLoadingContent = true;
                    }, maxRouteLoaderMs);
                }

                pinsStore.fetchGlobalPins();

                try {
                    if(hasInstantPosts) {
                        timelineStore.refreshOnAppVisible({
                            refreshReason: 'open',
                            minIntervalMs: 0
                        }).catch(() => {});
                    }
                    else {
                        const completed = await withFeedTimeout(timelineStore.initialLoad());

                        if(! completed) {
                            console.warn('Home feed timed out; rendering the available state');
                        }
                    }
                } catch (error) {
                    console.log(error);
                } finally {
                    if(routeLoaderTimer) {
                        window.clearTimeout(routeLoaderTimer);
                        routeLoaderTimer = null;
                    }

                    state.isLoading = false;
                    state.isLoadingContent = false;

                    setupFeedUpdateInterval();
                    setupRealtimeFeedUpdates();
                }
            });

            onUnmounted(() => {
                colibriEventBus.off(homeScrollRefreshEvent, handleHomeScrollRefresh);

                if(routeLoaderTimer) {
                    window.clearTimeout(routeLoaderTimer);
                }

                if(updateIntervalId) {
                    clearInterval(updateIntervalId);
                }

                if(realtimeChannel) {
                    realtimeChannel.stopListening(BRD.getEvent('TIMELINE_POST_CREATED'));
                }
			});

            const loadMorePosts = async () => {
				try {
					if(! state.isLoadingContent && ! state.noMoreContent && timelinePosts.value.length) {
						state.isLoadingContent = true;

						await timelineStore.loadNextPage().then(function(response) {
							let content = response.data.data;

							if(content.length) {
								state.noMoreContent = ! timelineStore.appendPosts(content);
							}
							else{
								state.noMoreContent = true;
							}
						}).catch((error) => {
							if(error.response) {
								state.noMoreContent = true;
							}
						});

						state.isLoadingContent = false;
					}
				} catch (error) {
					console.log(error);
				}
			}

            useInfiniteScroll({
                callback: loadMorePosts
            });

            return {
                refreshPublishedMedia: () => {
                    refreshLatestFeed();
                    useStoriesStore().fetchStoriesFeed().catch(() => {});
                },
                timelinePosts: timelinePosts,
                getTimelinePostKey: getTimelinePostKey,
                timelineStore: timelineStore,
                timelineFeedSessionId: timelineFeedSessionId,
                timelineFeedType: timelineFeedType,
                timelineRefreshReason: timelineRefreshReason,
                state: state,
                timelineNewPosts: timelineNewPosts,
                refreshHomeManually: refreshHomeManually,
                globalPinnedPosts: globalPinnedPosts,
                handlePostDelete: (postData) => {
                    postDeleter(postData);
                },
                applyTimelineUpdate: async () => {
                    await scrollWindowToTop();
                    timelineStore.applyUpdate();
                }
            };
        },
        components: {
            PublicationOutbox,
            StoriesFeed: StoriesFeed,
            TimelinePublication: TimelinePublication,
            TimelinePublicationSkeleton: TimelinePublicationSkeleton,
            VirtualizedPostList: VirtualizedPostList,
            PublicationEditorTrigger: PublicationEditorTrigger,
            TimelineContainer: TimelineContainer,
            FollowRecommendationList: FollowRecommendationList,
            NativeSponsoredPost: NativeSponsoredPost,
            ScrollTopButton: ScrollTopButton,
            HomeHeader: HomeHeader,
            SidedContentLayout: SidedContentLayout,
            FeedUpdate: FeedUpdate
        }
    });
</script>
