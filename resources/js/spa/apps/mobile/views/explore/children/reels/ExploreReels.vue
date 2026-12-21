<template>
	<div ref="swipeSurfaceRef" class="mobile-reels-viewport relative overflow-hidden bg-black text-white">
		<Teleport to="body">
			<PullToRefreshIndicator surface="dark" v-bind:distance="pullDistance" v-bind:pulling="isPulling" v-bind:refreshing="isPullRefreshing"></PullToRefreshIndicator>
		</Teleport>
		<div class="mobile-safe-overlay-top pointer-events-none absolute inset-x-0 top-0 z-40 bg-gradient-to-b from-black/90 via-black/55 to-transparent transition-opacity duration-150"
			v-bind:class="{ 'opacity-0 invisible': isHeaderHidden }">
				<div class="reel-mobile-header pointer-events-auto flex items-center">
					<button type="button" v-on:click="goBack" v-bind:aria-label="$t('labels.close')" class="size-11 shrink-0 rounded-full inline-flex-center text-white hover:bg-white/10">
					<SvgIcon name="arrow-left" type="solid" classes="size-6"></SvgIcon>
				</button>
					<div class="min-w-0 flex-1">
						<ExploreTabs surface="dark"></ExploreTabs>
				</div>
			</div>
			<div v-if="state.noNewReels" class="pointer-events-none absolute left-1/2 top-20 -translate-x-1/2 rounded-full bg-black/60 px-4 py-1.5 text-cap-l font-semibold text-white backdrop-blur" role="status">
				{{ $t('labels.no_new_reels') }}
			</div>
		</div>

		<div v-if="showInitialLoader" class="size-full inline-flex-center">
			<div class="colibri-primary-animation"></div>
		</div>

		<div v-else-if="posts.length"
			ref="scrollerRef"
			v-on:scroll.passive="handleScroll"
			v-on:touchstart.passive="handlePullStart"
			v-on:touchmove="handlePullMove"
			v-on:touchend.passive="handlePullEnd"
			v-on:touchcancel.passive="cancelPull"
			class="h-full [touch-action:pan-x_pinch-zoom] overflow-y-auto snap-y snap-mandatory overscroll-contain overflow-anchor-none reels-scrollbar">
			<div class="snap-none" v-bind:style="{ height: `${virtualTopSpacerPx}px` }"></div>
			<template v-for="(postData, index) in visiblePosts" v-bind:key="postData.id">
				<SponsoredReel
					v-if="postData.type === 'ad'"
					v-bind:adData="postData.ad"
					v-bind:active="activeIndex === (visibleWindow.start + index)"
						v-on:hide="hideSponsoredAd(postData)"
				></SponsoredReel>
				<div v-else-if="postData.archiveKey" class="h-full snap-start snap-always flex items-center justify-center bg-black" role="status">
					<div class="colibri-primary-animation" v-bind:aria-label="$t('labels.reels_loading_next')"></div>
				</div>
				<ReelItem
					v-else
					v-bind:postData="postData"
					v-bind:active="activeIndex === (visibleWindow.start + index)"
					v-bind:isNear="Math.abs(activeIndex - (visibleWindow.start + index)) <= nearRadius"
					v-bind:isNext="(visibleWindow.start + index) === preloadIndex"
					v-bind:isPrevious="(visibleWindow.start + index) === activeIndex - playbackDirection"
					v-bind:activeReady="activePlaybackId === posts[activeIndex]?.id && activePlaybackId !== null"
					v-bind:distanceFromActive="Math.abs(activeIndex - (visibleWindow.start + index))"
					v-bind:position="visibleWindow.start + index + 1"
					v-bind:feedSessionId="postData.feed_session_id || feedSessionId"
					v-on:interaction="handleReelInteraction"
					v-on:playback-ready="markActivePlaybackReady(postData.id)"
				></ReelItem>
			</template>
			<div class="snap-none" v-bind:style="{ height: `${virtualBottomSpacerPx}px` }"></div>
			<div v-if="hasTailSlot" v-bind:key="`tail-${posts.length}`" class="reel-tail-status h-full snap-start snap-always shrink-0 flex items-center justify-center bg-black text-white text-center" v-bind:role="activeIndex === posts.length ? 'status' : undefined" data-reel-tail-slot>
				<span v-if="isOffline && !feedExhausted">{{ $t('labels.offline') }}</span>
				<button v-else-if="showRetryLoadMore" type="button" class="rounded-full bg-white/15 px-5 py-2 text-par-s" v-on:click="retryFeed">{{ $t('labels.retry') }}</button>
				<span v-else-if="state.noMoreContent || feedExhausted">{{ $t('labels.reels_end_of_feed') }}</span>
				<div v-else class="colibri-primary-animation" v-bind:aria-label="$t('labels.reels_loading_next')"></div>
			</div>
		</div>

		<div v-else class="size-full inline-flex-center px-8 text-center">
			<div>
				<p class="text-par-s text-white/65">
					{{ state.initialLoadFailed ? $t('labels.reels_load_failed') : $t('empty_state.empty') }}
				</p>
				<button v-if="state.initialLoadFailed" type="button" class="mt-4 rounded-full bg-white/15 px-5 py-2 text-par-s" v-on:click="retryFeed">
					{{ $t('labels.retry') }}
				</button>
			</div>
		</div>
	</div>
</template>

<script>
	import { computed, defineComponent, nextTick, onMounted, onUnmounted, reactive, ref, watch } from 'vue';
	import { useRoute, useRouter } from 'vue-router';
	import { buildViewportWindow } from '@/kernel/services/feed-session/index.js';
	import { maintainReelCardWindow } from '@/kernel/services/feed-session/reels-card-window.js';
	import { canResumeReelRoute } from '@/kernel/services/feed-session/reels-resume.js';
	import { resolveReelTouchAction } from '@/kernel/services/feed-session/reels-touch-navigation.js';
	import { getNetworkProfileSnapshot, subscribeNetworkProfile } from '@/kernel/services/network/index.js';
	import { queueMetric } from '@/kernel/services/performance/index.js';
	import { prefetchReelsPlaybackWindow } from '@/kernel/services/media-prefetch/index.js';
	import { useExploreReelsStore } from '@M/store/explore/reels.store.js';
	import { mobileExploreSwipeSequence, useSwipeRouteNavigation } from '@/kernel/vue/composables/swipe-route-navigation/index.js';
	import { usePullToRefresh } from '@/kernel/vue/composables/pull-to-refresh/index.js';
	import { useAutoHideHeader } from '@M/core/services/auto-hide-header.js';

	import ReelItem from '@M/components/reels/ReelItem.vue';
	import SponsoredReel from '@M/components/reels/SponsoredReel.vue';
	import ExploreTabs from '@M/views/explore/parts/ExploreTabs.vue';
	import SvgIcon from '@/kernel/vue/components/icons/SvgIcon.vue';
	import PullToRefreshIndicator from '@M/components/general/pull-to-refresh/PullToRefreshIndicator.vue';

	export default defineComponent({
		props: {
			hash_id: {
				type: String,
				default: ''
			}
		},
		setup: function(props) {
			const route = useRoute();
			const router = useRouter();
			const reelsStore = useExploreReelsStore();
			const swipeSurfaceRef = ref(null);
			const scrollerRef = ref(null);
			const { isHeaderHidden } = useAutoHideHeader({
				scrollTarget: scrollerRef
			});
			const activeIndex = ref(0);
			const state = reactive({
				isLoading: true,
				isLoadingContent: false,
				noMoreContent: false,
				initialLoadFailed: false,
				loadMoreFailed: false,
				networkProfile: getNetworkProfileSnapshot(),
				viewportHeight: 0,
				isRefreshing: false,
				noNewReels: false
			});

			let scrollFrame = null;
			let reelGesture = null;
			let unsubscribeNetworkProfile = null;
			let resumeRefreshTimer = null;
			let noNewReelsTimer = null;
			let skipNextRouteLoad = false;
			let feedGeneration = 0;
			let tailWaitStartedAt = 0;
			let entryStartedAt = 0;
			const seenReelIds = [];
			const playbackDirection = ref(1);
			const activePlaybackId = ref(null);
			let selectedPostId = null;
			let lastIndexChangeAt = 0;
			let navigationRevision = 0;
			let pageLatencyMs = 1200;
			let swipeIntervalMs = 900;
			let swipePlayback = null;
			let fastScrollUntil = 0;

			const preloadIndex = computed(() => {
				return posts.value[activeIndex.value] && !isOffline.value
					? activeIndex.value + playbackDirection.value
					: -1;
			});

			const isOffline = computed(() => Boolean(state.networkProfile.offline));
			const feedExhausted = computed(() => reelsStore.feedMeta.hasMore === false);
			const markActivePlaybackReady = (id) => {
				if(id !== posts.value[activeIndex.value]?.id || activePlaybackId.value === id) return;
				activePlaybackId.value = id;
				if(entryStartedAt) {
					queueMetric('reel_entry_first_frame_ms', Math.max(0, Date.now() - entryStartedAt), { category: 'explore' });
					entryStartedAt = 0;
				}
				prefetchReelsPlaybackWindow(posts.value, activeIndex.value, { posterOnly: false, direction: playbackDirection.value, upcomingOnly: true, playerOwned: true });
				if(swipePlayback?.id === id) {
					queueMetric('reel_swipe_first_frame', performance.now() - swipePlayback.startedAt, { category: 'explore' });
					finishSwipePlayback(true);
				}
			};

			const finishSwipePlayback = (ready = false) => {
				if(!swipePlayback) return;
				window.clearTimeout(swipePlayback.timeout);
				swipePlayback = null;
				queueMetric('reel_swipe_playback_ready', Number(ready), { category: 'explore' });
			};


			const posts = computed(() => {
				return reelsStore.posts;
			});

			const feedSessionId = computed(() => {
				return reelsStore.feedSessionId;
			});

			const hasPendingRefresh = computed(() => Boolean(reelsStore.pendingSessionId));

			const showInitialLoader = computed(() => {
				return state.isLoading && ! posts.value.length;
			});

			const showRetryLoadMore = computed(() => {
				return state.loadMoreFailed || reelsStore.pageLoadError;
			});

			const hasTailSlot = computed(() => posts.value.length > 0);

			const nearRadius = computed(() => {
				return state.networkProfile.reelsNearRadius;
			});

			const visibleWindow = computed(() => {
				return buildViewportWindow(posts.value.length, activeIndex.value, Math.max(3, nearRadius.value + 1), Math.max(5, nearRadius.value + 3));
			});

			const visiblePosts = computed(() => {
				if(! posts.value.length || visibleWindow.value.end < visibleWindow.value.start) {
					return [];
				}

				return posts.value.slice(visibleWindow.value.start, visibleWindow.value.end + 1);
			});

			const virtualTopSpacerPx = computed(() => {
				return Math.max(0, visibleWindow.value.start) * Math.max(0, state.viewportHeight);
			});

			const virtualBottomSpacerPx = computed(() => {
				return Math.max(0, posts.value.length - visibleWindow.value.end - 1) * Math.max(0, state.viewportHeight);
			});

			useSwipeRouteNavigation(swipeSurfaceRef, mobileExploreSwipeSequence);

			const syncViewportHeight = () => {
				state.viewportHeight = scrollerRef.value?.clientHeight || window.innerHeight || 0;
			};

			const warmPlaybackWindow = () => {
				maintainReelCardWindow(reelsStore, activeIndex.value);
				prefetchReelsPlaybackWindow(posts.value, activeIndex.value, { posterOnly: true, direction: playbackDirection.value, playerOwned: true });
			};

			const rememberSeenReel = (postData) => {
				const id = Number(postData?.id || 0);
				if(postData?.type === 'ad' || ! Number.isSafeInteger(id) || id <= 0) return;
				const existingIndex = seenReelIds.indexOf(id);
				if(existingIndex >= 0) seenReelIds.splice(existingIndex, 1);
				seenReelIds.push(id);
				if(seenReelIds.length > 20) seenReelIds.splice(0, seenReelIds.length - 20);
			};

			const saveReelsPosition = () => {
				reelsStore.rememberActivePost(posts.value[activeIndex.value]);
			};

			const activateIndex = (nextIndex) => {
				if(activeIndex.value === nextIndex) return;
				navigationRevision++;
				const now = performance.now();
				if(lastIndexChangeAt) swipeIntervalMs = Math.max(150, Math.min(2000, swipeIntervalMs * 0.7 + (now - lastIndexChangeAt) * 0.3));
				if(now - lastIndexChangeAt < 350) fastScrollUntil = now + 2000;
				lastIndexChangeAt = now;
				playbackDirection.value = nextIndex > activeIndex.value ? 1 : -1;
				activePlaybackId.value = null;
				finishSwipePlayback();
				entryStartedAt = 0;
				const target = posts.value[nextIndex];
				if(!target) {
					activeIndex.value = nextIndex;
					tailWaitStartedAt = now;
					selectedPostId = null;
					queueMetric('reel_tail_wait', 1, { category: 'explore' });
					maybeLoadMore();
					return;
				}
				if(tailWaitStartedAt) {
					queueMetric('reel_next_slot_wait_ms', now - tailWaitStartedAt, { category: 'explore' });
					tailWaitStartedAt = 0;
				}
				if(target && target.type !== 'ad') {
					swipePlayback = {
						id: target.id,
						startedAt: now,
						timeout: window.setTimeout(finishSwipePlayback, 10_000)
					};
				}
				activeIndex.value = nextIndex;
				selectedPostId = target.id;
				rememberSeenReel(posts.value[nextIndex]);
				reelsStore.activatePendingSession(nextIndex);
				saveReelsPosition();
				reelsStore.recordSwipe();
				reelsStore.maybeRerankTail({ activeIndex: nextIndex }).catch(() => {});
				warmPlaybackWindow();
			};

			const updateActiveIndex = () => {
				const scroller = scrollerRef.value;

				if(! scroller || ! scroller.clientHeight) {
					activeIndex.value = 0;
					syncViewportHeight();
					warmPlaybackWindow();
					return;
				}

				if(state.viewportHeight && state.viewportHeight !== scroller.clientHeight) {
					handleResize();
					return;
				}
				syncViewportHeight();
				const nextIndex = Math.max(0, Math.min(posts.value.length - 1 + Number(hasTailSlot.value), Math.round(scroller.scrollTop / scroller.clientHeight)));

				if(activeIndex.value === nextIndex) {
					return;
				}

				activateIndex(nextIndex);
			};

			const handleReelInteraction = (signal) => {
				const normalizedSignal = reelsStore.recordInteractionSignal(signal);

				if(! normalizedSignal) {
					return;
				}

				reelsStore.maybeRerankTail({
					activeIndex: activeIndex.value,
					threshold: normalizedSignal.immediateRerank ? 2.5 : 4,
					minIntervalMs: normalizedSignal.immediateRerank ? 1600 : 2500
				}).catch(() => {});
			};
			const hideSponsoredAd = async (postData) => {
				const removed = reelsStore.removePost(postData.id);
				if(!removed) return;
				activeIndex.value = Math.max(0, Math.min(removed.index, posts.value.length - 1));
				await nextTick();
				if(scrollerRef.value) scrollerRef.value.scrollTop = activeIndex.value * scrollerRef.value.clientHeight;
				warmPlaybackWindow();
			};

			const maybeLoadMore = async (force = false) => {
				const scroller = scrollerRef.value;

				if(isOffline.value || ! scroller || state.isLoadingContent || state.noMoreContent || feedExhausted.value || ! posts.value.length || (showRetryLoadMore.value && ! force)) {
					return;
				}

				const remaining = posts.value.length - activeIndex.value - 1;
				const slowNetwork = ['slow', 'very_slow'].includes(state.networkProfile.profile);
				const lookaheadScreens = Math.min(18, Math.max(slowNetwork || performance.now() < fastScrollUntil ? 10 : 6, Math.ceil(pageLatencyMs / swipeIntervalMs) + 3));

				if(! force && remaining > lookaheadScreens) {
					return;
				}

				state.isLoadingContent = true;
				state.loadMoreFailed = false;
				const generation = feedGeneration;
				const viewerKey = reelsStore.viewerKey;
				let resolvedPage = false;
				let emptyPages = 0;
				const pageStartedAt = performance.now();

				try {
					do {
						const previousCount = posts.value.length;
						const response = await reelsStore.loadNextPage();
						if(!response || generation !== feedGeneration || viewerKey !== reelsStore.viewerKey) return;
						if(!Array.isArray(response.data?.data)) throw new Error('Invalid Reels feed response.');
						const newPosts = response.data.data;
						resolvedPage = true;
						state.noMoreContent = reelsStore.feedMeta.hasMore === false || (reelsStore.feedMeta.hasMore === null && newPosts.length === 0);
						const appended = newPosts.length && reelsStore.appendPosts(newPosts);
						if(appended || posts.value.length > previousCount) {
							warmPlaybackWindow();
							break;
						}
						emptyPages++;
					} while(emptyPages < 3 && reelsStore.feedMeta.hasMore === true);

					if(emptyPages === 3 && !state.noMoreContent) state.loadMoreFailed = true;
				}
				catch(error) {
					if(generation === feedGeneration) state.loadMoreFailed = true;
				}
				finally {
					if(generation === feedGeneration) {
						if(resolvedPage || state.loadMoreFailed) {
							const elapsed = performance.now() - pageStartedAt;
							pageLatencyMs = pageLatencyMs * 0.6 + elapsed * 0.4;
							queueMetric('reel_feed_page_ms', elapsed, { category: 'explore' });
							queueMetric('reel_feed_page_error', Number(state.loadMoreFailed), { category: 'explore' });
						}
						state.isLoadingContent = false;
					}
				}
			};

			const scrollToIndex = (index) => {
				const scroller = scrollerRef.value;
				if(!scroller?.clientHeight || index < 0 || index >= posts.value.length + Number(hasTailSlot.value)) return;
				activateIndex(index);
				const revision = navigationRevision;
				scroller.scrollTop = index * scroller.clientHeight;
				nextTick(() => {
					if(revision === navigationRevision && scrollerRef.value === scroller) {
						scroller.scrollTop = index * scroller.clientHeight;
					}
				});
			};


			const retryOnReconnect = () => {
				nextTick(() => {
					if(!posts.value.length) retryFeed();
					else if(reelsStore.entryPagePending || showRetryLoadMore.value) maybeLoadMore(true);
				});
			};

			const retryFeed = async () => {
				if(! posts.value.length) {
					await loadReels();
					return;
				}

				await maybeLoadMore(true);
			};

			const refreshReels = async () => {
				if(state.isRefreshing || reelsStore.refreshInProgress || ! posts.value.length) return false;
				if(noNewReelsTimer) window.clearTimeout(noNewReelsTimer);
				state.noNewReels = false;
				state.isRefreshing = true;
				tailWaitStartedAt = 0;
				try {
					const activePost = posts.value[activeIndex.value];
					const activePostId = activePost?.type === 'ad' ? 0 : Number(activePost?.id || 0);
					const response = await reelsStore.refreshFirstPage({
						refreshReason: 'manual',
						activeIndex: activeIndex.value,
						activePostId,
						seenPostIds: seenReelIds
					});
					if(!response) return false;
					const refreshedPosts = Array.isArray(response?.data?.data) ? response.data.data : [];
					if(! refreshedPosts.length || Number(refreshedPosts[0]?.id) === activePostId) {
						state.noNewReels = true;
						noNewReelsTimer = window.setTimeout(() => { state.noNewReels = false; }, 2200);
						return false;
					}

					seenReelIds.splice(0, seenReelIds.length);
					activeIndex.value = 0;
					state.noMoreContent = false;
					state.loadMoreFailed = false;
					await nextTick();
					if(scrollerRef.value) scrollerRef.value.scrollTop = 0;
					selectedPostId = posts.value[0]?.id ?? null;
					rememberSeenReel(posts.value[0]);
					saveReelsPosition();
					warmPlaybackWindow();
					if(props.hash_id) {
						skipNextRouteLoad = true;
						await router.replace({ name: 'explore_reels' }).catch(() => { skipNextRouteLoad = false; });
						saveReelsPosition();
					}
					return true;
				}
				catch(error) {
					return false;
				}
				finally {
					state.isRefreshing = false;
				}
			};

			const {
				pullDistance: pullDistance,
				isPulling: isPulling,
				isRefreshing: isPullRefreshing,
				handleTouchStart: handleIndicatorTouchStart,
				handleTouchMove: handleIndicatorTouchMove,
				handleTouchEnd: handleIndicatorTouchEnd,
				handleTouchCancel: cancelIndicatorPull
			} = usePullToRefresh({
				onRefresh: refreshReels,
				scrollTarget: () => scrollerRef.value,
				enabled: () => !state.isLoading && !state.isRefreshing && !reelsStore.refreshInProgress,
				canStart: () => activeIndex.value === 0
			});

			const applyPendingRefresh = () => {
				if(! hasPendingRefresh.value) return;

				reelsStore.activatePendingSession(activeIndex.value + 3);
			};

			const refreshOnResume = () => {
				if(document.visibilityState === 'hidden') return;
				if(reelsStore.entryPagePending || reelsStore.entryPageRequest) return;
				if(state.isLoading) return;
				if(reelsStore.feedMeta.reelsStableSession) {
					maybeLoadMore();
					return;
				}
				if(document.visibilityState === 'hidden' || ! posts.value.length || state.isRefreshing) return;

				if(resumeRefreshTimer) window.clearTimeout(resumeRefreshTimer);
				resumeRefreshTimer = window.setTimeout(() => {
					resumeRefreshTimer = null;
					if(state.isRefreshing || reelsStore.refreshInProgress) return;
					const activePost = posts.value[activeIndex.value];
					reelsStore.refreshFirstPage({
						refreshReason: 'resume',
						activeIndex: activeIndex.value,
						activePostId: activePost?.hash_id || activePost?.id
					}).catch(() => {});
				}, 120);
			};

			const isGestureBlocked = (target) => Boolean(target?.closest?.('input, textarea, select, [role="dialog"], [data-reel-swipe-block]'));

			const handlePullStart = (event) => {
				handleIndicatorTouchStart(event);
				reelGesture = null;
				if(event.touches.length !== 1 || isGestureBlocked(event.target)) return;
				const touch = event.touches[0];
				reelGesture = { x: touch.clientX, y: touch.clientY, index: activeIndex.value, axis: null };
			};

			const handlePullMove = (event) => {
				handleIndicatorTouchMove(event);
				const gesture = reelGesture;
				if(!gesture || event.touches.length !== 1) return;
				const touch = event.touches[0];
				const dx = touch.clientX - gesture.x;
				const dy = touch.clientY - gesture.y;
				if(!gesture.axis && Math.max(Math.abs(dx), Math.abs(dy)) >= 6) {
					gesture.axis = Math.abs(dy) > Math.abs(dx) ? 'vertical' : 'horizontal';
				}
				if(gesture.axis === 'vertical' && event.cancelable) event.preventDefault();
			};

			const handlePullEnd = (event) => {
				const refreshed = handleIndicatorTouchEnd(event);
				const gesture = reelGesture;
				reelGesture = null;
				if(refreshed || !gesture || gesture.axis !== 'vertical' || event.changedTouches.length !== 1) return;
				const touch = event.changedTouches[0];
				const action = resolveReelTouchAction({ startIndex: gesture.index, deltaX: touch.clientX - gesture.x, deltaY: touch.clientY - gesture.y, scrollTop: scrollerRef.value?.scrollTop || 0 });
				if(action === 'next') scrollToIndex(gesture.index + 1);
				else if(action === 'previous') scrollToIndex(gesture.index - 1);
			};

			const cancelPull = () => {
				reelGesture = null;
				cancelIndicatorPull();
			};

			const handleScroll = () => {
				if(scrollFrame) {
					cancelAnimationFrame(scrollFrame);
				}

				scrollFrame = requestAnimationFrame(() => {
					scrollFrame = null;
					updateActiveIndex();
					maybeLoadMore();
				});
			};

			const loadReels = async () => {
				const generation = ++feedGeneration;
				const initialNavigation = navigationRevision;
				const checkpoint = !reelsStore.entryPostHashId && !route.query.ad_id
					&& (!props.hash_id || canResumeReelRoute(reelsStore.viewerKey, props.hash_id) || reelsStore.routeSeedHashId === props.hash_id)
					? reelsStore.getCheckpoint(props.hash_id) : null;
				const savedPostId = checkpoint?.postId || props.hash_id;
				entryStartedAt = reelsStore.playbackHandoff?.startedAt || Date.now();
				const routeEntryStartedAt = entryStartedAt;
				finishSwipePlayback();
				tailWaitStartedAt = 0;
				state.isLoadingContent = false;
				state.isLoading = true;
				state.noMoreContent = false;
				activePlaybackId.value = null;
				state.initialLoadFailed = false;
				state.loadMoreFailed = false;
				activeIndex.value = 0;
				selectedPostId = null;

				try {
					await reelsStore.initialLoad(props.hash_id, route.query.ad_id, {
						activePostId: savedPostId,
						resumeCheckpoint: checkpoint
					});
				}
				catch(error) {
					// A cached/seeded post remains playable while an expired session or
					// transient feed request recovers in the background.
					if(generation === feedGeneration) state.initialLoadFailed = ! reelsStore.posts.length;
				}
				finally {
					if(generation === feedGeneration) state.isLoading = false;

					nextTick(() => {
						if(generation !== feedGeneration) return;
						if(scrollerRef.value && navigationRevision === initialNavigation) {
							const restoredIndex = savedPostId
								? Math.max(0, posts.value.findIndex((post) => String(post.hash_id || post.id || '') === savedPostId))
								: 0;
							activeIndex.value = restoredIndex;
							scrollerRef.value.scrollTop = restoredIndex * scrollerRef.value.clientHeight;
						}

						updateActiveIndex();
						selectedPostId = posts.value[activeIndex.value]?.id ?? null;
						rememberSeenReel(posts.value[activeIndex.value]);
						saveReelsPosition();
						warmPlaybackWindow();
						queueMetric('reel_entry_ui_ms', Math.max(0, Date.now() - routeEntryStartedAt), { category: 'explore' });
						maybeLoadMore();
					});
				}
				};

			const handleResize = () => {
				const previousHeight = state.viewportHeight;
				syncViewportHeight();
				if(previousHeight === state.viewportHeight) return;
				if(scrollerRef.value) {
					const index = activeIndex.value;
					nextTick(() => {
						const scroller = scrollerRef.value;
						if(scroller) scroller.scrollTop = index * scroller.clientHeight;
					});
					return;
				}
				updateActiveIndex();
			};

			onMounted(() => {
				unsubscribeNetworkProfile = subscribeNetworkProfile((networkProfile) => {
					state.networkProfile = networkProfile;
					syncViewportHeight();
					warmPlaybackWindow();
				});

				document.addEventListener('visibilitychange', refreshOnResume);
				window.addEventListener('pageshow', refreshOnResume);
				window.addEventListener('zulors:app-resume', refreshOnResume);
				window.addEventListener('resize', handleResize);
				window.visualViewport?.addEventListener('resize', handleResize);
				window.addEventListener('online', retryOnReconnect);
				loadReels();
			});

			onUnmounted(() => {
				++feedGeneration;
				finishSwipePlayback();
				tailWaitStartedAt = 0;
				reelsStore.detachEntryPage();
				reelsStore.abortFeedRequest();
				document.removeEventListener('visibilitychange', refreshOnResume);
				window.removeEventListener('pageshow', refreshOnResume);
				window.removeEventListener('zulors:app-resume', refreshOnResume);
				if(resumeRefreshTimer) window.clearTimeout(resumeRefreshTimer);
				if(noNewReelsTimer) window.clearTimeout(noNewReelsTimer);
				unsubscribeNetworkProfile?.();
				window.removeEventListener('resize', handleResize);
				window.visualViewport?.removeEventListener('resize', handleResize);
				window.removeEventListener('online', retryOnReconnect);

				if(scrollFrame) {
					cancelAnimationFrame(scrollFrame);
				}
			});

				watch(() => [props.hash_id, route.query.ad_id, reelsStore.viewerKey], async () => {
					if(skipNextRouteLoad) {
						skipNextRouteLoad = false;
						return;
					}
					await loadReels();
				});

				watch(() => posts.value[activeIndex.value]?.archiveKey, (key, previous) => {
					if(previous && !key) saveReelsPosition();
				});

				watch(() => posts.value.length, (length, previousLength) => {
				let selectedIndex = activeIndex.value;
				const anchor = selectedPostId === null ? -1 : posts.value.findIndex(post => post.id === selectedPostId);
				if(anchor >= 0 && anchor !== selectedIndex) {
					selectedIndex = anchor;
					activeIndex.value = anchor;
					nextTick(() => {
						if(activeIndex.value === anchor && scrollerRef.value) scrollerRef.value.scrollTop = anchor * scrollerRef.value.clientHeight;
					});
				}
				if(tailWaitStartedAt && activeIndex.value === previousLength && length > previousLength) {
					const waitStartedAt = tailWaitStartedAt;
					tailWaitStartedAt = 0;
					queueMetric('reel_next_slot_wait_ms', performance.now() - waitStartedAt, { category: 'explore' });
					const target = posts.value[activeIndex.value];
					if(target && target.type !== 'ad') {
						swipePlayback = { id: target.id, startedAt: waitStartedAt, timeout: window.setTimeout(finishSwipePlayback, 10_000) };
					}
					selectedPostId = target?.id ?? null;
					rememberSeenReel(target);
					saveReelsPosition();
				} else {
					activeIndex.value = Math.max(0, Math.min(activeIndex.value, Math.max(0, length - 1 + Number(hasTailSlot.value))));
				}
				warmPlaybackWindow();
				nextTick(() => {
					const scroller = scrollerRef.value;
					if(scroller && selectedIndex === activeIndex.value && length > previousLength) {
						scroller.scrollTop = selectedIndex * scroller.clientHeight;
					}
					updateActiveIndex();
					maybeLoadMore();
				});
			});

			return {
				hasTailSlot,
				isOffline,
				reelsStore,
				feedExhausted,
				preloadIndex,
				playbackDirection,
				markActivePlaybackReady,
				isHeaderHidden,
				state: state,
				posts: posts,
				showInitialLoader: showInitialLoader,
				showRetryLoadMore: showRetryLoadMore,
				hasPendingRefresh: hasPendingRefresh,
				applyPendingRefresh: applyPendingRefresh,
				retryFeed: retryFeed,
				refreshReels: refreshReels,
				pullDistance: pullDistance,
				isPulling: isPulling,
				isPullRefreshing: isPullRefreshing,
				handlePullStart: handlePullStart,
				handlePullMove: handlePullMove,
				handlePullEnd: handlePullEnd,
				cancelPull: cancelPull,
				feedSessionId: feedSessionId,
				nearRadius: nearRadius,
				visibleWindow: visibleWindow,
				visiblePosts: visiblePosts,
				virtualTopSpacerPx: virtualTopSpacerPx,
				virtualBottomSpacerPx: virtualBottomSpacerPx,
				handleReelInteraction: handleReelInteraction,
					hideSponsoredAd: hideSponsoredAd,
				swipeSurfaceRef: swipeSurfaceRef,
				scrollerRef: scrollerRef,
				activeIndex: activeIndex,
				handleScroll: handleScroll,
				goBack: () => {
					if(window.history.length > 1) {
						router.back();
					}
					else {
						router.push({
							name: 'explore_posts'
						});
					}
				}
			};
		},
		components: {
			PullToRefreshIndicator: PullToRefreshIndicator,
			ReelItem: ReelItem,
			SponsoredReel: SponsoredReel,
			ExploreTabs: ExploreTabs,
			SvgIcon: SvgIcon
		}
	});
</script>

<style scoped>
	.reels-scrollbar {
		scrollbar-width: none;
	}

	.reels-scrollbar::-webkit-scrollbar {
		display: none;
	}
</style>
