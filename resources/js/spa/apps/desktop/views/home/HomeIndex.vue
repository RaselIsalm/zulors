<template>
    <div v-if="state.isLoading" class="zulors-boot-shell zulors-boot-shell--desktop zulors-route-loader" role="status" aria-label="Loading Zulors">
        <span class="zulors-boot-corner zulors-boot-corner--left">{{ $t('labels.hi_there') }}</span>
        <span class="zulors-boot-corner zulors-boot-corner--right">{{ $t('labels.one_moment') }}...</span>
        <img v-bind:src="$embedder('assets.logos.url')" alt="Logo" class="zulors-boot-logo">
    </div>

    <div v-else ref="pullSurfaceRef" v-on:touchstart.passive="handlePullStart" v-on:touchmove="handlePullMove" v-on:touchend.passive="handlePullEnd" v-on:touchcancel.passive="cancelPull">
    <SidedContentLayout>
        <template v-slot:content>
            <TimelineContainer>
                <HomeHeader></HomeHeader>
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
                    <div v-if="timelinePosts.length">
                    <p v-if="state.refreshFailed" role="status" class="mx-4 my-3 rounded-lg bg-fill-qt px-3 py-2 text-center text-sm">
                        {{ $t('labels.home_feed_refresh_failed') }}
                        <button type="button" class="ml-2 underline" v-on:click="retryHomeRefresh">{{ $t('labels.retry') }}</button>
                    </p>
                    <p v-if="state.paginationFailed" role="status" class="py-3 text-center text-sm">
                        Could not load more posts.
                        <button type="button" class="underline" @click="retryNextPage">{{ $t('labels.retry') }}</button>
                    </p>
                    <VirtualizedPostList ref="timelineListRef" class="block" v-bind:items="timelinePosts" v-bind:getKey="getTimelinePostKey" v-bind:estimatedItemHeight="760">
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
                                {{ state.feedLoadFailed ? $t('labels.home_feed_load_failed') : $t('empty_state.home.posts') }}
                            </p>
                            <button v-if="state.feedLoadFailed" type="button" class="mx-auto mt-3 block rounded-full bg-fill-qt px-4 py-2 text-par-s" v-on:click="retryInitialFeed">
                                {{ $t('labels.retry') }}
                            </button>
							<RouterLink v-else v-bind:to="{ name: 'explore_people' }" class="mx-auto mt-3 block w-fit rounded-full bg-fill-qt px-4 py-2 text-par-s">
								{{ $t('labels.more_suggestions') }}
							</RouterLink>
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
    <Teleport to="body">
        <PullToRefreshIndicator v-bind:distance="pullDistance" v-bind:pulling="isPulling" v-bind:refreshing="isPullRefreshing"></PullToRefreshIndicator>
    </Teleport>
    </div>
</template>

<script>
    import { defineComponent, reactive, onMounted, onActivated, computed, onUnmounted, ref, nextTick, watch } from 'vue';
    import { onBeforeRouteLeave } from 'vue-router';
    import { useTimelineStore } from '@D/store/timeline/timeline.store.js';
    import { usePinsStore } from '@D/store/timeline/pins.store.js';
    import { useDeletePost } from '@/kernel/vue/composables/delete-post/index.js';
    import { useInfiniteScroll } from '@/kernel/vue/composables/infinite-scroll/index.js';
    import { useInstantRevalidation } from '@/kernel/vue/composables/instant-revalidation/index.js';
    import { usePullToRefresh } from '@/kernel/vue/composables/pull-to-refresh/index.js';
    import { homeScrollRefreshEvent, scrollWindowToTop } from '@/kernel/vue/composables/home-scroll-refresh/index.js';
    import { colibriEventBus } from '@/kernel/events/bus/index.js';
    import BRD from '@/kernel/websockets/brd/index.js';
    import { queueMetric } from '@/kernel/services/performance/index.js';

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
    import PullToRefreshIndicator from '@/apps/mobile/components/general/pull-to-refresh/PullToRefreshIndicator.vue';

    const maxRouteLoaderMs = 120;
    const feedLoadTimeoutMs = 10000;
    let hasMountedHomeInSpaSession = false;
    let savedHomeScrollAnchor = null;
    let savedHomePosts = [];
    let savedHomeViewerScopeGeneration = null;
    let homeFeedUpdatePromise = null;
    const savedAnchorInteractionEvents = ['wheel', 'touchstart', 'pointerdown', 'keydown'];
    const clearSavedHomeScrollAnchor = () => {
        savedHomeScrollAnchor = null;
        savedAnchorInteractionEvents.forEach((eventName) => window.removeEventListener(eventName, clearSavedHomeScrollAnchor));
    };
    const preserveAnchorUntilHomeInteraction = () => {
        savedAnchorInteractionEvents.forEach((eventName) => window.addEventListener(eventName, clearSavedHomeScrollAnchor, { once: true, passive: true }));
    };

    const isFeedCancellationError = (error) => error?.name === 'AbortError'
        || error?.name === 'CanceledError'
        || error?.code === 'ERR_CANCELED'
        || error?.__CANCEL__ === true;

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
            const homeFeedStartedAt = performance.now();
            const preserveHomeAnchorOnEntry = hasMountedHomeInSpaSession;
            hasMountedHomeInSpaSession = true;
            let hasActivatedHomeOnce = false;
            let isRefreshingOnActivation = false;
            let firstPostMetricQueued = false;
            const state = reactive({
                isLoading: true,
                isLoadingContent: false,
                feedLoadFailed: false,
                refreshFailed: false,
                noMoreContent: false,
                paginationFailed: false,
                isUpdating: false,
                filter: {
                    page: 1
                }
            });

            let updateIntervalId = null;
            let realtimeChannel = null;
            let routeLoaderTimer = null;
            let isHomeTapRefreshing = false;
            let isHomeRouteActive = true;
            const pullSurfaceRef = ref(null);
            const timelineListRef = ref(null);
            const { postDeleter } = useDeletePost();
            const timelineStore = useTimelineStore();
            const pinsStore = usePinsStore();

            const timelinePosts = computed(() => {
                return timelineStore.posts;
            });

            const applyFetchedTimelineUpdates = async ({ preserveAnchor = false } = {}) => {
                const listComponent = timelineListRef.value;
                const canRestoreAnchor = preserveAnchor && typeof listComponent?.restoreScrollAnchor === 'function';
                const anchor = canRestoreAnchor
                    ? (savedHomeScrollAnchor || listComponent.captureScrollAnchor?.())
                    : null;
                const hasUpdates = Boolean(timelineStore.pendingSnapshot || timelineStore.update.length);
                if(hasUpdates) {
                    timelineStore.applyUpdate({ preserveExistingPosts: preserveAnchor });
                    state.noMoreContent = false;
                    state.paginationFailed = false;
                }

                if(preserveAnchor && savedHomePosts.length) {
                    if(savedHomeViewerScopeGeneration === timelineStore.viewerScopeGeneration) {
                        const currentIds = new Set(timelineStore.posts.map((postData) => postData.id));
                        timelineStore.appendPosts(savedHomePosts.filter((postData) => !currentIds.has(postData.id)));
                    }
                    savedHomePosts = [];
                    savedHomeViewerScopeGeneration = null;
                }
                if(!hasUpdates && !anchor) return false;

                await nextTick();

                if(canRestoreAnchor) {
                    if(anchor) {
                        await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));
                    }
                    const restored = anchor ? await listComponent.restoreScrollAnchor?.(anchor) : false;
                    if(restored) preserveAnchorUntilHomeInteraction();
                }

                return true;
            };

            const refreshHomeAfterActivation = async () => {
                if(isRefreshingOnActivation || document.hidden) return;
                isRefreshingOnActivation = true;

                try {
                    const inFlightRequest = timelineStore.firstPagePromise || timelineStore.warmPromise;
                    if(inFlightRequest) {
                        await inFlightRequest;
                        await applyFetchedTimelineUpdates({ preserveAnchor: true });
                    }
                    await updateHomeFeed();
                    await applyFetchedTimelineUpdates({ preserveAnchor: true });
                }
                catch (error) {
                    if(!isFeedCancellationError(error)) {
                        state.refreshFailed = timelinePosts.value.length > 0;
                        console.log(error);
                    }
                }
                finally {
                    isRefreshingOnActivation = false;
                }
            };

            watch(() => timelinePosts.value.length, async (count) => {
                if(! count || firstPostMetricQueued) return;
                firstPostMetricQueued = true;
                await nextTick();
                queueMetric('home_feed_first_post', performance.now() - homeFeedStartedAt, { category: 'timeline' });
            }, { immediate: true, flush: 'post' });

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

            const updateHomeFeed = async () => {
                if(homeFeedUpdatePromise) return homeFeedUpdatePromise;

                const request = timelineStore.updateFeed();
                homeFeedUpdatePromise = request;
                try {
                    return await request;
                }
                finally {
                    if(homeFeedUpdatePromise === request) homeFeedUpdatePromise = null;
                }
            };

            const refreshLatestFeed = async () => {
                if(state.isUpdating || document.hidden || (!timelinePosts.value.length
                    && (state.isLoading || state.isLoadingContent || state.feedLoadFailed))
                    || timelineStore.isRefreshingFirstPage || timelineStore.firstPagePromise || timelineStore.warmPromise) {
                    return;
                }

                state.isUpdating = true;

                try {
                    await updateHomeFeed();
                    state.refreshFailed = false;
                    if(isHomeRouteActive) {
                        await applyFetchedTimelineUpdates({ preserveAnchor: true });
                    }

                } catch (error) {
                    state.refreshFailed = timelinePosts.value.length > 0 && !isFeedCancellationError(error);
                    if(!isFeedCancellationError(error)) console.log(error);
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

            const retryNextPage = () => {
                state.paginationFailed = false;
                return loadMorePosts();
            };

            const retryHomeRefresh = () => refreshLatestFeed();

            const handleHomeScrollRefresh = async () => {
                if(isHomeTapRefreshing) {
                    return;
                }

                isHomeTapRefreshing = true;

                try {
                    state.refreshFailed = false;
                    await scrollWindowToTop();
                    await timelineStore.refreshFirstPage({
                        refreshReason: 'home_tap',
                        attempts: 3
                    });
                    await applyFetchedTimelineUpdates();
                    pinsStore.fetchGlobalPins();
                } catch (error) {
                    state.refreshFailed = timelinePosts.value.length > 0 && !isFeedCancellationError(error);
                    if(!isFeedCancellationError(error)) console.log(error);
                } finally {
                    isHomeTapRefreshing = false;
                }
            };

            const refreshHomeManually = async () => {
                if(state.isLoading || isHomeTapRefreshing) return;
                isHomeTapRefreshing = true;
                try {
                    state.refreshFailed = false;
                    await nextTick();
                    await timelineStore.refreshFirstPage({ refreshReason: 'pull' });
                    await applyFetchedTimelineUpdates();
                    pinsStore.fetchGlobalPins();
                }
                catch (error) {
                    state.refreshFailed = timelinePosts.value.length > 0 && !isFeedCancellationError(error);
                }
                finally {
                    isHomeTapRefreshing = false;
                }
            };

            const {
                pullDistance: pullDistance,
                isPulling: isPulling,
                isRefreshing: isPullRefreshing,
                handleTouchStart: handlePullStart,
                handleTouchMove: handlePullMove,
                handleTouchEnd: handlePullEnd,
                handleTouchCancel: cancelPull
            } = usePullToRefresh({
                onRefresh: refreshHomeManually,
                scrollTarget: () => window,
                enabled: () => !state.isLoading
            });

            const loadInitialFeed = async (firstRequest = timelineStore.initialLoad()) => {
                state.feedLoadFailed = false;
                state.isLoadingContent = true;
                let request = firstRequest;

                for(let attempt = 0; attempt < 2; attempt++) {
                    try {
                        const completed = await withFeedTimeout(request);
                        if(completed || timelinePosts.value.length) return true;

                        if(attempt === 0) {
                            request = timelineStore.retryInitialLoad();
                            continue;
                        }
                    }
                    catch(error) {
                        if(isFeedCancellationError(error) && attempt === 0) {
                            request = timelineStore.firstPagePromise || timelineStore.retryInitialLoad();
                            continue;
                        }

						break;
                    }
                }

                if(!timelinePosts.value.length) timelineStore.abortFeedRequest();
                state.feedLoadFailed = ! timelinePosts.value.length;
                return ! state.feedLoadFailed;
            };

            const retryInitialFeed = async () => {
                try {
                    await loadInitialFeed(timelineStore.retryInitialLoad());
                }
                finally {
                    state.isLoadingContent = false;
                }
            };

            onMounted(async () => {
                isHomeRouteActive = true;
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

                pinsStore.fetchGlobalPins();

                try {
                    if(hasInstantPosts) {
                        if(preserveHomeAnchorOnEntry) {
                            await refreshHomeAfterActivation();
                        }
                        else {
                            await timelineStore.refreshOnAppVisible({
                                refreshReason: 'open',
                                minIntervalMs: 0,
                                attempts: 2
                            });
                            await applyFetchedTimelineUpdates();
                        }
                    }
                    else {
                        await loadInitialFeed(earlyLoad || timelineStore.initialLoad());
                        await applyFetchedTimelineUpdates({ preserveAnchor: preserveHomeAnchorOnEntry });
                    }
                } catch (error) {
                    state.feedLoadFailed = !timelinePosts.value.length && !isFeedCancellationError(error);
                    state.refreshFailed = timelinePosts.value.length > 0 && !isFeedCancellationError(error);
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

            onActivated(() => {
                isHomeRouteActive = true;
                if(!hasActivatedHomeOnce) {
                    hasActivatedHomeOnce = true;
                    return;
                }

                refreshHomeAfterActivation();
            });

            onBeforeRouteLeave(() => {
                isHomeRouteActive = false;
                const listComponent = timelineListRef.value;
                if(typeof listComponent?.captureScrollAnchor === 'function') {
                    const anchor = listComponent.captureScrollAnchor?.();
                    savedHomeScrollAnchor = anchor;
                    savedHomePosts = anchor
                        ? timelineStore.posts.filter((postData) => postData.type !== 'ad' || `ad:${postData.id}` === anchor.key)
                        : [];
                    savedHomeViewerScopeGeneration = anchor ? timelineStore.viewerScopeGeneration : null;
                    savedAnchorInteractionEvents.forEach((eventName) => window.removeEventListener(eventName, clearSavedHomeScrollAnchor));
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
								timelineStore.appendPosts(content);
                                state.noMoreContent = response?.data?.meta?.feed?.has_more === false;
							}
							else{
								state.noMoreContent = response?.data?.meta?.feed?.has_more !== true;
							}
						}).catch((error) => {
							if(!isFeedCancellationError(error)) {
                                state.paginationFailed = true;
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
                retryInitialFeed,
                timelineListRef,
                refreshPublishedMedia: () => {
                    refreshLatestFeed();
                    useStoriesStore().fetchStoriesFeed().catch(() => {});
                },
                timelinePosts: timelinePosts,
                getTimelinePostKey: getTimelinePostKey,
                retryNextPage,
                retryHomeRefresh,
                timelineStore: timelineStore,
                timelineFeedSessionId: timelineFeedSessionId,
                timelineFeedType: timelineFeedType,
                timelineRefreshReason: timelineRefreshReason,
                state: state,
                pullSurfaceRef: pullSurfaceRef,
                pullDistance: pullDistance,
                isPulling: isPulling,
                isPullRefreshing: isPullRefreshing,
                handlePullStart: handlePullStart,
                handlePullMove: handlePullMove,
                handlePullEnd: handlePullEnd,
                cancelPull: cancelPull,
                globalPinnedPosts: globalPinnedPosts,
                handlePostDelete: (postData) => {
                    postDeleter(postData);
                },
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
            PullToRefreshIndicator: PullToRefreshIndicator,
        }
    });
</script>
