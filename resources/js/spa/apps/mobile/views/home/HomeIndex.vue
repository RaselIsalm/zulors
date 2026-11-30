<template>
	<div v-if="state.isLoading" class="zulors-boot-shell zulors-boot-shell--mobile zulors-route-loader" role="status" aria-label="Loading Zulors">
		<img v-bind:src="$embedder('assets.logos.url')" alt="Logo" class="zulors-boot-logo">
	</div>

	<div v-else ref="swipeSurfaceRef" v-on:touchstart.passive="handlePullStart" v-on:touchend.passive="handlePullEnd">
		<TimelineContainer>
			<div v-if="state.isManualRefreshing" class="flex justify-center py-2" role="status" aria-label="Refreshing Home feed"><div class="colibri-primary-animation"></div></div>
	        <div class="px-4 pb-3 pt-3">
	            <StoriesFeed></StoriesFeed>
                <PublicationOutbox @published="refreshPublishedMedia" />
	        </div>
	        <Border height="h-2" opacity="opacity-30"></Border>
			<div class="pb-6">
	            <FeedUpdate v-if="timelineNewPosts.length" v-bind:posts="timelineNewPosts" v-on:click="applyTimelineUpdate"></FeedUpdate>
				<div v-if="timelinePosts.length">
					<VirtualizedPostList class="block" v-bind:items="timelinePosts" v-bind:getKey="getTimelinePostKey" v-bind:estimatedItemHeight="640">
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
							<FollowRecommendation v-if="(index + 1) % 35 === 0" v-bind:key="`follow-${index}`"></FollowRecommendation>
						</template>
					</VirtualizedPostList>

					<div v-if="state.isLoadingContent">
						<div class="flex justify-center my-4">
							<div class="colibri-primary-animation"></div>
						</div>
					</div>
				</div>
				<div v-else-if="state.isLoadingContent">
					<TimelinePublicationSkeleton v-for="i in 5" v-bind:key="i"></TimelinePublicationSkeleton>
				</div>
				<div v-else>
					<div class="py-32">
						<p class="text-lab-sc text-par-s text-center">
							{{ $t('empty_state.home.posts') }}
						</p>
					</div>
				</div>
			</div>
		</TimelineContainer>
	</div>
</template>

<script>
    import { defineComponent, reactive, onMounted, computed, onUnmounted, ref } from 'vue';
    import { useTimelineStore } from '@M/store/timeline/timeline.store.js';
    import { useDeletePost } from '@/kernel/vue/composables/delete-post/index.js';
    import { useInfiniteScroll } from '@/kernel/vue/composables/infinite-scroll/index.js';
    import { useInstantRevalidation } from '@/kernel/vue/composables/instant-revalidation/index.js';
    import { homeScrollRefreshEvent, scrollWindowToTop } from '@/kernel/vue/composables/home-scroll-refresh/index.js';
    import { mobileHomeSwipeSequence, useSwipeRouteNavigation } from '@/kernel/vue/composables/swipe-route-navigation/index.js';
    import { colibriEventBus } from '@/kernel/events/bus/index.js';
    import BRD from '@/kernel/websockets/brd/index.js';

    import TimelinePublication from '@M/components/timeline/feed/TimelinePublication.vue';
    import TimelinePublicationSkeleton from '@M/components/timeline/feed/TimelinePublicationSkeleton.vue';
    import TimelineContainer from '@M/components/timeline/feed/TimelineContainer.vue';
    import VirtualizedPostList from '@/kernel/vue/components/lists/VirtualizedPostList.vue';
    import StoriesFeed from '@M/components/stories/feed/StoriesFeed.vue';
    import { useStoriesStore } from '@M/store/stories/stories.store.js';
    import PublicationOutbox from '@/kernel/vue/components/media/publications/PublicationOutbox.vue';
    import NativeSponsoredPost from '@M/components/ads/NativeSponsoredPost.vue';
    import FollowRecommendation from '@M/components/recommend/follow/FollowRecommendation.vue';
    import FeedUpdate from '@M/components/timeline/update/FeedUpdate.vue';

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
            const swipeSurfaceRef = ref(null);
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
            let pullStart = null;

            const { postDeleter } = useDeletePost();

            const timelineStore = useTimelineStore();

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

            useSwipeRouteNavigation(swipeSurfaceRef, mobileHomeSwipeSequence);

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
                    await timelineStore.refreshFirstPage({ refreshReason: 'pull' });
                    await scrollWindowToTop();
                    timelineStore.applyUpdate();
                }
                finally {
                    state.isManualRefreshing = false;
                }
            };

            const handlePullStart = (event) => {
                pullStart = window.scrollY <= 2 && event.touches.length === 1
                    ? { x: event.touches[0].clientX, y: event.touches[0].clientY }
                    : null;
            };

            const handlePullEnd = (event) => {
                if(! pullStart || event.changedTouches.length !== 1) return;
                const deltaX = event.changedTouches[0].clientX - pullStart.x;
                const deltaY = event.changedTouches[0].clientY - pullStart.y;
                pullStart = null;
                if(deltaY > 80 && Math.abs(deltaX) < 40 && window.scrollY <= 2) {
                    refreshHomeManually().catch(() => {});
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

            const loadMorePost = async () => {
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

					}
				} catch (error) {
					console.log(error);
				} finally {
					state.isLoadingContent = false;
				}
			}

            useInfiniteScroll({
                callback: loadMorePost
            });

            return {
                refreshPublishedMedia: () => {
                    refreshLatestFeed();
                    useStoriesStore().fetchStoriesFeed().catch(() => {});
                },
                swipeSurfaceRef: swipeSurfaceRef,
                handlePullStart: handlePullStart,
                handlePullEnd: handlePullEnd,
                timelinePosts: timelinePosts,
                getTimelinePostKey: getTimelinePostKey,
                timelineStore: timelineStore,
                timelineFeedSessionId: timelineFeedSessionId,
                timelineFeedType: timelineFeedType,
                timelineRefreshReason: timelineRefreshReason,
                state: state,
                timelineNewPosts: timelineNewPosts,
                handlePostDelete: (postData) => {
                    postDeleter(postData, (postId) => {
                        toastSuccess(__t('toast.media.post_deleted'));
                    });
                },
                applyTimelineUpdate: async () => {
                    await scrollWindowToTop();
                    timelineStore.applyUpdate();
                }
            };
        },
        components: {
            PublicationOutbox,
            TimelinePublication: TimelinePublication,
            TimelinePublicationSkeleton: TimelinePublicationSkeleton,
            TimelineContainer: TimelineContainer,
            VirtualizedPostList: VirtualizedPostList,
            StoriesFeed: StoriesFeed,
            NativeSponsoredPost: NativeSponsoredPost,
            FollowRecommendation: FollowRecommendation,
            FeedUpdate: FeedUpdate
        }
    });
</script>
