<template>
	<div ref="swipeSurfaceRef" v-on:touchstart.passive="handlePullStart" v-on:touchmove="handlePullMove" v-on:touchend.passive="handlePullEnd" v-on:touchcancel.passive="cancelPull">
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
                    <p v-if="state.refreshFailed" role="status" class="mx-4 my-3 rounded-lg bg-fill-qt px-3 py-2 text-center text-sm">
                        {{ $t('labels.home_feed_refresh_failed') }}
                        <button type="button" class="ml-2 underline" v-on:click="retryHomeRefresh">{{ $t('labels.retry') }}</button>
                    </p>
                    <p v-if="state.paginationFailed" role="status" class="py-3 text-center text-sm">
                        Could not load more posts.
                        <button type="button" class="underline" @click="retryNextPage">{{ $t('labels.retry') }}</button>
                    </p>
					<VirtualizedPostList ref="timelineListRef" class="block" v-bind:items="timelinePosts" v-bind:getKey="getTimelinePostKey" v-bind:estimatedItemHeight="640">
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
							<RouterLink v-else v-bind:to="{ name: 'explore_people' }" class="mx-auto mt-3 block w-fit rounded-full bg-fill-qt px-4 py-2 text-par-s">
								{{ $t('labels.more_suggestions') }}
							</RouterLink>
					</div>
				</div>
			</div>
		</TimelineContainer>
	</div>
</template>

<script>
    import { defineComponent, defineAsyncComponent, reactive, onMounted, onActivated, computed, onUnmounted, ref, nextTick, watch } from 'vue';
    import { onBeforeRouteLeave } from 'vue-router';
    import { useTimelineStore } from '@M/store/timeline/timeline.store.js';
    import { useDeletePost } from '@/kernel/vue/composables/delete-post/index.js';
    import { useInfiniteScroll } from '@/kernel/vue/composables/infinite-scroll/index.js';
    import { useInstantRevalidation } from '@/kernel/vue/composables/instant-revalidation/index.js';
    import { usePullToRefresh } from '@/kernel/vue/composables/pull-to-refresh/index.js';
    import { homeScrollRefreshEvent, scrollWindowToTop } from '@/kernel/vue/composables/home-scroll-refresh/index.js';
    import { mobileHomeSwipeSequence, useSwipeRouteNavigation } from '@/kernel/vue/composables/swipe-route-navigation/index.js';
    import { colibriEventBus } from '@/kernel/events/bus/index.js';
    import BRD from '@/kernel/websockets/brd/index.js';
    import { queueMetric } from '@/kernel/services/performance/index.js';

    import TimelinePublication from '@M/components/timeline/feed/TimelinePublication.vue';
    import TimelinePublicationSkeleton from '@M/components/timeline/feed/TimelinePublicationSkeleton.vue';
    import TimelineContainer from '@M/components/timeline/feed/TimelineContainer.vue';
    import VirtualizedPostList from '@/kernel/vue/components/lists/VirtualizedPostList.vue';
    import StoriesFeed from '@M/components/stories/feed/StoriesFeed.vue';
    import { useStoriesStore } from '@M/store/stories/stories.store.js';
    import PublicationOutbox from '@/kernel/vue/components/media/publications/PublicationOutbox.vue';
    import PullToRefreshIndicator from '@M/components/general/pull-to-refresh/PullToRefreshIndicator.vue';

    const initialCacheReadTimeoutMs = 120;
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
            const swipeSurfaceRef = ref(null);
            const timelineListRef = ref(null);
            const state = reactive({
                isLoadingContent: true,
                feedLoadFailed: false,
                refreshFailed: false,
                noMoreContent: false,
                paginationFailed: false,
                isUpdating: false,
                isManualRefreshing: false,
                filter: {
                    page: 1
                }
            });

            let updateIntervalId = null;
            let realtimeChannel = null;
            let isHomeTapRefreshing = false;
            let isHomeRouteActive = true;

            const { postDeleter } = useDeletePost();

            const timelineStore = useTimelineStore();
            const cachedAtEntry = timelineStore.posts.some(post => post.type !== 'ad');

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

            watch(() => Math.max(timelineStore.lastFirstPageLoadedAt, timelineStore.feedCacheHydratedAt), (timestamp) => {
                const boot = window.__zulorsBoot;
                const bridge = window.ZulorsStartup;
                if (!timestamp || !bridge?.rememberHomePreview || !boot?.serverAuthenticated
                    || String(boot.authUserId) !== String(boot.serverAuthUserId)) return;

                const posts = timelinePosts.value.filter(post => post.type !== 'ad'
                    && !post.meta?.is_sensitive && !post.meta?.is_optimistic && post.content && post.hash_id)
                    .slice(0, 4).map(post => ({
                        hash: post.hash_id,
                        author: String(post.relations?.user?.name || post.relations?.user?.username || '').slice(0, 80),
                        text: String(post.content).slice(0, 500),
                    }));
                try {
                    bridge.rememberHomePreview(JSON.stringify({
                        viewer: String(boot.authUserId),
                        timestamp,
                        posts,
                        dark: document.documentElement.dataset.theme === 'dark',
                    }));
                }
                catch {}
            }, { flush: 'post', immediate: true });

            watch(() => timelinePosts.value.some(post => post.type !== 'ad'), async (hasPost) => {
                if(!hasPost || firstPostMetricQueued) return;
                firstPostMetricQueued = true;
                await nextTick();
                requestAnimationFrame(() => requestAnimationFrame(() => {
                    if (!swipeSurfaceRef.value?.isConnected) return;
                    queueMetric('home_feed_first_post', performance.now() - homeFeedStartedAt, {
                        category: 'timeline',
                        cache_status: cachedAtEntry ? 'hit' : 'miss',
                    });
                    window.ZulorsStartup?.homeContentReady?.();
                }));
            }, { immediate: true, flush: 'post' });

            watch(() => state.isLoadingContent, (loading) => {
                if (loading || timelinePosts.value.length) return;
                requestAnimationFrame(() => requestAnimationFrame(() => {
                    if (swipeSurfaceRef.value?.isConnected && !state.isLoadingContent) {
                        window.ZulorsStartup?.homeContentReady?.();
                    }
                }));
            });

            const getTimelinePostKey = (postData, index) => postData?.type === 'ad'
                ? `ad:${postData.id}`
                : (postData?.hash_id || postData?.id || index);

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
                    timeoutMs: initialCacheReadTimeoutMs
                });
            };

            useSwipeRouteNavigation(swipeSurfaceRef, mobileHomeSwipeSequence);

            const refreshLatestFeed = async () => {
                if(state.isUpdating || document.hidden || (!timelinePosts.value.length
                    && (state.isLoadingContent || state.feedLoadFailed))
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
                minDelay: 2000,
                shouldRun: () => !state.isLoadingContent && timelinePosts.value.length > 0 && !document.hidden
            });

            const retryNextPage = () => {
                state.paginationFailed = false;
                return loadMorePost();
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
                } catch (error) {
                    state.refreshFailed = timelinePosts.value.length > 0 && !isFeedCancellationError(error);
                    if(!isFeedCancellationError(error)) console.log(error);
                } finally {
                    isHomeTapRefreshing = false;
                }
            };

            const refreshHomeManually = async () => {
                if(state.isManualRefreshing) return;
                state.isManualRefreshing = true;
                try {
                    state.refreshFailed = false;
                    await nextTick();
                    await timelineStore.refreshFirstPage({ refreshReason: 'pull' });
                    await applyFetchedTimelineUpdates();
                }
                catch (error) {
                    state.refreshFailed = timelinePosts.value.length > 0 && !isFeedCancellationError(error);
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
                enabled: () => timelinePosts.value.length > 0 || !state.isLoadingContent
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
								timelineStore.appendPosts(content);
                                state.noMoreContent = response?.data?.meta?.feed?.has_more === false;
							}
							else{
								state.noMoreContent = response?.data?.meta?.feed?.has_more !== true;
							}
						}).catch((error) => {
							if(error.response) {
								state.noMoreContent = response?.data?.meta?.feed?.has_more !== true;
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
                timelineListRef,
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
                retryNextPage,
                retryHomeRefresh,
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
            NativeSponsoredPost: defineAsyncComponent(() => import('@M/components/ads/NativeSponsoredPost.vue')),
            FollowRecommendation: defineAsyncComponent(() => import('@M/components/recommend/follow/FollowRecommendation.vue')),
            PullToRefreshIndicator: PullToRefreshIndicator,
        }
    });
</script>
