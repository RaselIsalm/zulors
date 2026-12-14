<template>
	<div v-if="state.isLoading" class="zulors-boot-shell zulors-boot-shell--mobile zulors-route-loader" role="status" aria-label="Loading Zulors">
		<img v-bind:src="$embedder('assets.logos.url')" alt="Logo" class="zulors-boot-logo">
	</div>

	<div v-else ref="swipeSurfaceRef" v-on:touchstart.passive="handlePullStart" v-on:touchmove="handlePullMove" v-on:touchend.passive="handlePullEnd" v-on:touchcancel.passive="cancelPull">
		<Teleport to="body">
			<PullToRefreshIndicator v-bind:distance="pullDistance" v-bind:pulling="isPulling" v-bind:refreshing="isRefreshing"></PullToRefreshIndicator>
		</Teleport>
		<TimelineContainer>
	        <div class="px-4 pb-3 pt-3">
	            <StoriesFeed></StoriesFeed>
                <PublicationOutbox @published="refreshPublishedMedia" />
	        </div>
	        <Border height="h-2" opacity="opacity-30"></Border>
			<div class="pb-6">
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
							{{ state.feedLoadFailed ? $t('labels.home_feed_load_failed') : $t('empty_state.home.posts') }}
						</p>
                            <button v-if="state.feedLoadFailed" type="button" class="mx-auto mt-3 block rounded-full bg-fill-qt px-4 py-2 text-par-s" v-on:click="retryInitialFeed">
                                {{ $t('labels.retry') }}
                            </button>
					</div>
				</div>
			</div>
		</TimelineContainer>
	</div>
</template>

<script>
    import { defineComponent, reactive, onMounted, computed, onUnmounted, ref, nextTick } from 'vue';
    import { useTimelineStore } from '@M/store/timeline/timeline.store.js';
    import { useDeletePost } from '@/kernel/vue/composables/delete-post/index.js';
    import { useInfiniteScroll } from '@/kernel/vue/composables/infinite-scroll/index.js';
    import { useInstantRevalidation } from '@/kernel/vue/composables/instant-revalidation/index.js';
    import { usePullToRefresh } from '@/kernel/vue/composables/pull-to-refresh/index.js';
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
    import PullToRefreshIndicator from '@M/components/general/pull-to-refresh/PullToRefreshIndicator.vue';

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
                feedLoadFailed: false,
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

                    if(timelineStore.update.length) {
                        timelineStore.applyUpdate();
                    }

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
                        refreshReason: 'home_tap',
                        attempts: 3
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
                    timelineStore.previewRefreshImmediately();
                    await nextTick();
                    await timelineStore.refreshFirstPage({ refreshReason: 'pull' });
                    timelineStore.applyUpdate();
                }
                finally {
                    state.isManualRefreshing = false;
                }
            };

            const {
                pullDistance: pullDistance,
                isPulling: isPulling,
                isRefreshing: isRefreshing,
                handleTouchStart: handlePullStart,
                handleTouchMove: handlePullMove,
                handleTouchEnd: handlePullEnd,
                handleTouchCancel: cancelPull
            } = usePullToRefresh({
                onRefresh: refreshHomeManually,
                scrollTarget: () => window,
                enabled: () => !state.isLoading
            });

            const retryInitialFeed = async () => {
                state.feedLoadFailed = false;
                state.isLoadingContent = true;
                try {
                    state.feedLoadFailed = ! await withFeedTimeout(timelineStore.initialLoad());
                } catch {
                    state.feedLoadFailed = true;
                } finally {
                    state.isLoadingContent = false;
                }
            };

            onMounted(async () => {
                colibriEventBus.on(homeScrollRefreshEvent, handleHomeScrollRefresh);

                const earlyLoad = timelinePosts.value.length ? null : timelineStore.initialLoad();
                earlyLoad?.catch(() => {});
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
                        const completed = await withFeedTimeout(earlyLoad || timelineStore.initialLoad());

                        if(! completed) {
                            state.feedLoadFailed = !timelinePosts.value.length;
                        }
                    }
                } catch (error) {
                    state.feedLoadFailed = !timelinePosts.value.length;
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
                retryInitialFeed,
                refreshPublishedMedia: () => {
                    refreshLatestFeed();
                    useStoriesStore().fetchStoriesFeed().catch(() => {});
                },
                swipeSurfaceRef: swipeSurfaceRef,
                pullDistance: pullDistance,
                isPulling: isPulling,
                isRefreshing: isRefreshing,
                handlePullStart: handlePullStart,
                handlePullMove: handlePullMove,
                handlePullEnd: handlePullEnd,
                cancelPull: cancelPull,
                timelinePosts: timelinePosts,
                getTimelinePostKey: getTimelinePostKey,
                timelineStore: timelineStore,
                timelineFeedSessionId: timelineFeedSessionId,
                timelineFeedType: timelineFeedType,
                timelineRefreshReason: timelineRefreshReason,
                state: state,
                handlePostDelete: (postData) => {
                    postDeleter(postData, (postId) => {
                        toastSuccess(__t('toast.media.post_deleted'));
                    });
                },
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
            PullToRefreshIndicator: PullToRefreshIndicator,
        }
    });
</script>
