<template>
	<div class="reels-desktop-viewport fixed inset-0 z-[900] overflow-hidden bg-[#05070a] text-white">
		<Teleport to="body">
			<PullToRefreshIndicator surface="dark" v-bind:distance="pullDistance" v-bind:pulling="isPulling" v-bind:refreshing="isPullRefreshing"></PullToRefreshIndicator>
		</Teleport>
		<div class="pointer-events-none absolute inset-0 bg-[linear-gradient(90deg,#05070a_0%,#101418_48%,#05070a_100%)]"></div>

		<div class="reels-desktop-heading fixed left-6 top-5 z-[930] flex items-center gap-3">
			<RouterLink v-bind:to="{ name: 'explore_posts' }" class="size-11 rounded-full bg-white/10 backdrop-blur inline-flex-center text-white transition hover:bg-white/15">
				<SvgIcon name="arrow-left" type="solid" classes="size-6"></SvgIcon>
			</RouterLink>

			<div class="leading-none">
				<p class="text-par-m font-bold text-white">{{ $t('labels.reels') }}</p>
				<p class="mt-1 text-cap-l text-white/50">{{ $t('labels.explore') }}</p>
			</div>
		</div>

		<button type="button" v-on:click="refreshReels" v-bind:disabled="state.isRefreshing" class="reels-desktop-refresh fixed right-24 top-7 z-[930] size-11 rounded-full text-white/85 inline-flex-center transition hover:bg-white/10 disabled:opacity-50" aria-label="Refresh Reels">
			<SvgIcon name="refresh-cw-04" type="line" classes="size-5" v-bind:class="{ 'animate-spin': state.isRefreshing }"></SvgIcon>
		</button>

		<button
			v-if="hasPendingRefresh"
			type="button"
			class="fixed left-1/2 top-7 z-[930] -translate-x-1/2 rounded-full bg-white/15 px-4 py-2 text-cap-l font-semibold text-white backdrop-blur"
			v-on:click="applyPendingRefresh"
		>
			{{ $t('labels.new_posts') }}
		</button>

		<button
			type="button"
			v-on:click="closeReels" v-bind:aria-label="$t('labels.close')"
			class="reels-desktop-close fixed right-8 top-7 z-[930] size-11 rounded-full text-white/85 inline-flex-center transition hover:bg-white/10 hover:text-white"
		>
			<SvgIcon name="x" type="solid" classes="size-8"></SvgIcon>
		</button>

		<div class="reels-desktop-navigation fixed right-7 top-1/2 z-[930] flex -translate-y-1/2 flex-col gap-4">
			<button
				type="button"
				v-bind:disabled="! canGoPrevious" v-bind:aria-label="$t('labels.reels_previous')"
				v-on:click="goPrevious"
				class="size-14 rounded-full bg-white/10 text-white backdrop-blur inline-flex-center transition hover:bg-white/15 disabled:cursor-default disabled:opacity-30"
			>
				<SvgIcon name="chevron-up" type="solid" classes="size-8"></SvgIcon>
			</button>

			<button
				type="button"
				v-bind:disabled="! canGoNext" v-bind:aria-label="$t('labels.reels_next')"
				v-on:click="goNext"
				class="size-14 rounded-full bg-white/10 text-white backdrop-blur inline-flex-center transition hover:bg-white/15 disabled:cursor-default disabled:opacity-30"
			>
				<SvgIcon name="chevron-down" type="solid" classes="size-8"></SvgIcon>
			</button>
		</div>

		<div
			ref="scrollerRef"
			v-on:scroll.passive="handleScroll"
			v-on:wheel="handleWheel"
			v-on:touchstart.passive="handlePullStart"
			v-on:touchmove="handlePullMove"
			v-on:touchend.passive="handlePullEnd"
			v-on:touchcancel.passive="cancelPull"
			class="overflow-anchor-none relative z-10 h-[100dvh] snap-y snap-mandatory overflow-y-auto overscroll-contain bg-transparent hidden-scroll"
		>
			<div v-if="showInitialLoader" class="h-[100dvh] inline-flex-center text-white">
				<div class="colibri-primary-animation"></div>
			</div>

			<template v-else-if="posts.length">
				<div class="snap-none" v-bind:style="{ height: `${virtualTopSpacerPx}px` }"></div>
				<template v-for="(postData, index) in visiblePosts" v-bind:key="postData.id">
					<SponsoredReel
						v-if="postData.type === 'ad'"
						v-bind:adData="postData.ad"
						v-bind:active="state.activeIndex === (visibleWindow.start + index)"
						v-on:hide="hideSponsoredAd(postData)"
					></SponsoredReel>
					<div v-else-if="postData.archiveKey" class="h-full snap-start snap-always flex items-center justify-center bg-black" role="status">
						<div class="colibri-primary-animation" v-bind:aria-label="$t('labels.reels_loading_next')"></div>
					</div>
					<ReelItem
						v-else
						v-bind:postData="postData"
						v-bind:active="(visibleWindow.start + index) === state.activeIndex"
						v-bind:isNear="Math.abs((visibleWindow.start + index) - state.activeIndex) <= nearRadius"
						v-bind:isNext="(visibleWindow.start + index) === preloadIndex"
						v-bind:isPrevious="(visibleWindow.start + index) === state.activeIndex - playbackDirection"
						v-bind:activeReady="activePlaybackId === posts[state.activeIndex]?.id && activePlaybackId !== null"
						v-bind:distanceFromActive="Math.abs((visibleWindow.start + index) - state.activeIndex)"
						v-bind:position="visibleWindow.start + index"
						v-bind:feedSessionId="postData.feed_session_id || reelsStore.feedSessionId"
						v-on:interaction="handleReelInteraction"
					v-on:playback-ready="markActivePlaybackReady(postData.id)"
					></ReelItem>
				</template>
				<div class="snap-none" v-bind:style="{ height: `${virtualBottomSpacerPx}px` }"></div>
			<div v-if="hasTailSlot" v-bind:key="`tail-${posts.length}`" class="reel-tail-status h-full snap-start snap-always shrink-0 flex items-center justify-center bg-black text-white text-center" v-bind:role="state.activeIndex === posts.length ? 'status' : undefined" data-reel-tail-slot>
				<span v-if="isOffline && !feedExhausted">{{ $t('labels.offline') }}</span>
				<button v-else-if="showRetryLoadMore" type="button" class="rounded-full bg-white/15 px-5 py-2 text-par-s" v-on:click="retryFeed">{{ $t('labels.retry') }}</button>
				<span v-else-if="state.noMoreContent || feedExhausted">{{ $t('labels.reels_end_of_feed') }}</span>
				<div v-else class="colibri-primary-animation" v-bind:aria-label="$t('labels.reels_loading_next')"></div>
			</div>


			</template>

			<div v-else class="h-[100dvh] inline-flex-center bg-transparent px-10 text-center text-white/70">
				<div>
					<SvgIcon name="video-recorder" type="line" classes="size-12 mx-auto mb-4 text-white/45"></SvgIcon>
					<p class="text-par-s">{{ state.initialLoadFailed ? $t('labels.reels_load_failed') : $t('empty_state.empty') }}</p>
					<button v-if="state.initialLoadFailed" type="button" class="mt-4 rounded-full bg-white/15 px-5 py-2 text-par-s text-white" v-on:click="retryFeed">
						{{ $t('labels.retry') }}
					</button>
				</div>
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
	import { getNetworkProfileSnapshot, subscribeNetworkProfile } from '@/kernel/services/network/index.js';
	import { queueMetric } from '@/kernel/services/performance/index.js';
	import { prefetchReelsPlaybackWindow } from '@/kernel/services/media-prefetch/index.js';
	import { useExploreReelsStore } from '@D/store/explore/reels.store.js';
	import { usePullToRefresh } from '@/kernel/vue/composables/pull-to-refresh/index.js';

	import ReelItem from '@D/components/reels/ReelItem.vue';
	import SponsoredReel from '@D/components/reels/SponsoredReel.vue';
	import SvgIcon from '@/kernel/vue/components/icons/SvgIcon.vue';
	import PullToRefreshIndicator from '@/apps/mobile/components/general/pull-to-refresh/PullToRefreshIndicator.vue';

	export default defineComponent({
		props: {
			hash_id: {
				type: String,
				default: ''
			}
		},
		setup: function(props) {
			const scrollerRef = ref(null);
			const route = useRoute();
			const router = useRouter();
			const reelsStore = useExploreReelsStore();
			let previousBodyOverflow = '';
			let previousHtmlOverflow = '';

			const state = reactive({
				isLoading: true,
				isLoadingMore: false,
				noMoreContent: false,
				initialLoadFailed: false,
				loadMoreFailed: false,
				isRefreshing: false,
				activeIndex: 0,
				networkProfile: getNetworkProfileSnapshot(),
				viewportHeight: 0
			});

			let unsubscribeNetworkProfile = null;
			let resumeRefreshTimer = null;
			let wheelUnlockTimer = null;
			let wheelGestureLocked = false;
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
				return posts.value[state.activeIndex] && !isOffline.value
					? state.activeIndex + playbackDirection.value
					: -1;
			});

			const isOffline = computed(() => Boolean(state.networkProfile.offline));
			const feedExhausted = computed(() => reelsStore.feedMeta.hasMore === false);
			const markActivePlaybackReady = (id) => {
				if(id !== posts.value[state.activeIndex]?.id || activePlaybackId.value === id) return;
				activePlaybackId.value = id;
				if(entryStartedAt) {
					queueMetric('reel_entry_first_frame_ms', Math.max(0, Date.now() - entryStartedAt), { category: 'explore' });
					entryStartedAt = 0;
				}
				prefetchReelsPlaybackWindow(posts.value, state.activeIndex, { posterOnly: false, direction: playbackDirection.value, upcomingOnly: true, playerOwned: true });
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

			const hasPendingRefresh = computed(() => Boolean(reelsStore.pendingSessionId));

			const canGoPrevious = computed(() => {
				return state.activeIndex > 0;
			});

			const showInitialLoader = computed(() => {
				return state.isLoading && ! posts.value.length;
			});

			const showRetryLoadMore = computed(() => {
				return state.loadMoreFailed || reelsStore.pageLoadError;
			});

			const canGoNext = computed(() => {
				return state.activeIndex < posts.value.length - 1 + Number(hasTailSlot.value);
			});

			const hasTailSlot = computed(() => posts.value.length > 0);

			const nearRadius = computed(() => {
				return state.networkProfile.reelsNearRadius;
			});

			const visibleWindow = computed(() => {
				return buildViewportWindow(posts.value.length, state.activeIndex, Math.max(3, nearRadius.value + 1), Math.max(5, nearRadius.value + 3));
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

			const syncViewportHeight = () => {
				state.viewportHeight = scrollerRef.value?.clientHeight || window.innerHeight || 0;
			};

			const handleResize = () => {
				const scroller = scrollerRef.value;
				if(!scroller || scroller.clientHeight === state.viewportHeight) return;
				const index = state.activeIndex;
				syncViewportHeight();
				nextTick(() => {
					if(scrollerRef.value === scroller && state.activeIndex === index) scroller.scrollTop = index * scroller.clientHeight;
				});
			};

			const warmPlaybackWindow = () => {
				maintainReelCardWindow(reelsStore, state.activeIndex);
				prefetchReelsPlaybackWindow(posts.value, state.activeIndex, { posterOnly: true, direction: playbackDirection.value, playerOwned: true });
			};

			const rememberSeenReel = (postData) => {
				const id = Number(postData?.id || 0);
				if(postData?.type === 'ad' || ! Number.isSafeInteger(id) || id <= 0) return;
				const existingIndex = seenReelIds.indexOf(id);
				if(existingIndex >= 0) seenReelIds.splice(existingIndex, 1);
				seenReelIds.push(id);
				if(seenReelIds.length > 20) seenReelIds.splice(0, seenReelIds.length - 20);
				reelsStore.rememberActivePost(postData);
			};

			const activateIndex = (nextIndex) => {
				if(state.activeIndex === nextIndex) return;
				navigationRevision++;
				const now = performance.now();
				if(lastIndexChangeAt) swipeIntervalMs = Math.max(150, Math.min(2000, swipeIntervalMs * 0.7 + (now - lastIndexChangeAt) * 0.3));
				if(now - lastIndexChangeAt < 350) fastScrollUntil = now + 2000;
				lastIndexChangeAt = now;
				playbackDirection.value = nextIndex > state.activeIndex ? 1 : -1;
				activePlaybackId.value = null;
				finishSwipePlayback();
				entryStartedAt = 0;
				const target = posts.value[nextIndex];
				if(!target) {
					state.activeIndex = nextIndex;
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
				state.activeIndex = nextIndex;
				selectedPostId = target.id;
				rememberSeenReel(posts.value[nextIndex]);
				reelsStore.lastActivePostId = String(posts.value[nextIndex]?.hash_id || posts.value[nextIndex]?.id || '');
				reelsStore.activatePendingSession(nextIndex);
				reelsStore.recordSwipe();
				reelsStore.maybeRerankTail({ activeIndex: nextIndex }).catch(() => {});
				warmPlaybackWindow();
			};

			const updateActiveIndex = () => {
				const scroller = scrollerRef.value;

				if(! scroller?.clientHeight) {
					syncViewportHeight();
					return;
				}

				if(state.viewportHeight && state.viewportHeight !== scroller.clientHeight) {
					handleResize();
					return;
				}
				syncViewportHeight();
				const nextIndex = Math.max(0, Math.min(posts.value.length - 1 + Number(hasTailSlot.value), Math.round(scroller.scrollTop / scroller.clientHeight)));

				if(state.activeIndex === nextIndex) {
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
					activeIndex: state.activeIndex,
					threshold: normalizedSignal.immediateRerank ? 2.5 : 4,
					minIntervalMs: normalizedSignal.immediateRerank ? 1600 : 2500
				}).catch(() => {});
			};
			const hideSponsoredAd = async (postData) => {
				const removed = reelsStore.removePost(postData.id);
				if(!removed) return;
				state.activeIndex = Math.max(0, Math.min(removed.index, posts.value.length - 1));
				await nextTick();
				if(scrollerRef.value) scrollerRef.value.scrollTop = state.activeIndex * scrollerRef.value.clientHeight;
				warmPlaybackWindow();
			};

			const scrollToIndex = (index) => {
				const scroller = scrollerRef.value;

				if(! scroller?.clientHeight || ! posts.value.length) {
					return false;
				}

				const safeIndex = Math.max(0, Math.min(posts.value.length - 1 + Number(hasTailSlot.value), index));

				activateIndex(safeIndex);
				const revision = navigationRevision;
				scroller.scrollTop = safeIndex * scroller.clientHeight;
				nextTick(() => {
					if(revision === navigationRevision && scrollerRef.value === scroller) {
						scroller.scrollTop = safeIndex * scroller.clientHeight;
					}
				});
			};

			const maybeLoadMore = async (force = false) => {
				const scroller = scrollerRef.value;

				if(isOffline.value || ! scroller || state.isLoadingMore || state.noMoreContent || feedExhausted.value || ! posts.value.length || (showRetryLoadMore.value && ! force)) {
					return;
				}

				const remaining = posts.value.length - state.activeIndex - 1;

				const slowNetwork = ['slow', 'very_slow'].includes(state.networkProfile.profile);
				const lookaheadScreens = Math.min(18, Math.max(slowNetwork || performance.now() < fastScrollUntil ? 10 : 6, Math.ceil(pageLatencyMs / swipeIntervalMs) + 3));

				if(! force && remaining > lookaheadScreens) {
					return;
				}

				state.isLoadingMore = true;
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
						state.isLoadingMore = false;
					}
				}
			};

			const goNext = () => {
				const targetIndex = state.activeIndex + 1;
				if(targetIndex < posts.value.length + Number(hasTailSlot.value)) scrollToIndex(targetIndex);
			};

			const retryOnReconnect = () => {
				nextTick(() => {
					if(!posts.value.length) retryFeed();
					else if(reelsStore.entryPagePending || showRetryLoadMore.value) maybeLoadMore(true);
				});
			};

			const retryFeed = async () => {
				if(! posts.value.length) {
					await loadInitial();
					return;
				}

				await maybeLoadMore(true);
			};

			const refreshReels = async () => {
				if(state.isRefreshing || reelsStore.refreshInProgress || ! posts.value.length) return false;
				state.isRefreshing = true;
				tailWaitStartedAt = 0;
				try {
					const activePost = posts.value[state.activeIndex];
					const activePostId = activePost?.type === 'ad' ? 0 : Number(activePost?.id || 0);
					const response = await reelsStore.refreshFirstPage({
						refreshReason: 'manual',
						activeIndex: state.activeIndex,
						activePostId,
						seenPostIds: seenReelIds
					});
					if(!response) return false;
					const refreshedPosts = Array.isArray(response?.data?.data) ? response.data.data : [];
					if(! refreshedPosts.length || Number(refreshedPosts[0]?.id) === activePostId) return false;
					seenReelIds.splice(0, seenReelIds.length);
					state.activeIndex = 0;
					state.noMoreContent = false;
					state.loadMoreFailed = false;
					await nextTick();
					if(scrollerRef.value) scrollerRef.value.scrollTop = 0;
					selectedPostId = posts.value[0]?.id ?? null;
					rememberSeenReel(posts.value[0]);
					reelsStore.lastActivePostId = String(posts.value[0]?.hash_id || posts.value[0]?.id || '');
					warmPlaybackWindow();
					if(props.hash_id) {
						skipNextRouteLoad = true;
						await router.replace({ name: 'explore_reels' }).catch(() => { skipNextRouteLoad = false; });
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
				handleTouchStart: handlePullStart,
				handleTouchMove: handlePullMove,
				handleTouchEnd: handlePullEnd,
				handleTouchCancel: cancelPull
			} = usePullToRefresh({
				onRefresh: refreshReels,
				scrollTarget: () => scrollerRef.value,
				enabled: () => !state.isLoading && !state.isRefreshing && !reelsStore.refreshInProgress,
				canStart: () => state.activeIndex === 0
			});

			const applyPendingRefresh = () => {
				if(! hasPendingRefresh.value) return;
				reelsStore.activatePendingSession(state.activeIndex + 3);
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
					const activePost = posts.value[state.activeIndex];
					reelsStore.refreshFirstPage({
						refreshReason: 'resume',
						activeIndex: state.activeIndex,
						activePostId: activePost?.id
					}).catch(() => {});
				}, 120);
			};

			const goPrevious = () => scrollToIndex(state.activeIndex - 1);

			const handleWheel = (event) => {
				if(event.ctrlKey || Math.abs(event.deltaY) < 12 || Math.abs(event.deltaX) > Math.abs(event.deltaY)) return;
				if(event.target?.closest?.('button, a, input, textarea, select, [role="dialog"], [data-reel-swipe-block]')) return;
				event.preventDefault();
				if(wheelUnlockTimer) window.clearTimeout(wheelUnlockTimer);
				wheelUnlockTimer = window.setTimeout(() => {
					wheelGestureLocked = false;
					wheelUnlockTimer = null;
				}, 180);
				if(wheelGestureLocked) return;
				wheelGestureLocked = true;
				if(event.deltaY > 0) goNext();
				else goPrevious();
			};

			const handleScroll = () => {
				updateActiveIndex();
				maybeLoadMore();
			};

			const closeReels = () => {
				if(window.history.state?.back) {
					router.back();
				}
				else {
					router.push({
						name: 'explore_posts'
					});
				}
			};

			const handleKeydown = (event) => {
				if(event.target?.closest?.('input, textarea, select, [contenteditable="true"], [role="dialog"]')) return;
				if(event.key === 'Escape') {
					closeReels();
				}
				else if(event.key === 'ArrowUp') {
					event.preventDefault();
					goPrevious();
				}
				else if(event.key === 'ArrowDown') {
					event.preventDefault();
					goNext();
				}
			};

			const lockPageScroll = () => {
				previousBodyOverflow = document.body.style.overflow;
				previousHtmlOverflow = document.documentElement.style.overflow;

				document.body.style.overflow = 'hidden';
				document.documentElement.style.overflow = 'hidden';
			};

			const unlockPageScroll = () => {
				document.body.style.overflow = previousBodyOverflow;
				document.documentElement.style.overflow = previousHtmlOverflow;
			};

			const loadInitial = async () => {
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
				state.isLoadingMore = false;
				state.isLoading = true;
				state.noMoreContent = false;
				activePlaybackId.value = null;
				state.initialLoadFailed = false;
				state.loadMoreFailed = false;
				state.activeIndex = 0;
				selectedPostId = null;

				try {
					await reelsStore.initialLoad(props.hash_id, route.query.ad_id, { activePostId: savedPostId, resumeCheckpoint: checkpoint });
				} catch(error) {
					if(generation === feedGeneration) state.initialLoadFailed = ! reelsStore.posts.length;
				} finally {
					if(generation === feedGeneration) state.isLoading = false;

					nextTick(() => {
						if(generation !== feedGeneration) return;
						if(scrollerRef.value && navigationRevision === initialNavigation) {
							const restoredIndex = savedPostId ? posts.value.findIndex((post) => String(post.hash_id || post.id) === savedPostId) : -1;
							state.activeIndex = Math.max(0, restoredIndex);
							scrollerRef.value.scrollTop = state.activeIndex * scrollerRef.value.clientHeight;
						}

						syncViewportHeight();
						updateActiveIndex();
						warmPlaybackWindow();
						selectedPostId = posts.value[state.activeIndex]?.id ?? null;
						rememberSeenReel(posts.value[state.activeIndex]);
						queueMetric('reel_entry_ui_ms', Math.max(0, Date.now() - routeEntryStartedAt), { category: 'explore' });
						maybeLoadMore();
					});
				}
				};

				onMounted(() => {
					unsubscribeNetworkProfile = subscribeNetworkProfile((networkProfile) => {
						state.networkProfile = networkProfile;
						syncViewportHeight();
						warmPlaybackWindow();
					});

				lockPageScroll();
				window.addEventListener('keydown', handleKeydown);
				window.addEventListener('resize', handleResize);
				window.visualViewport?.addEventListener('resize', handleResize);
				window.addEventListener('online', retryOnReconnect);
				document.addEventListener('visibilitychange', refreshOnResume);
				window.addEventListener('pageshow', refreshOnResume);
				window.addEventListener('zulors:app-resume', refreshOnResume);
				loadInitial();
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
				if(wheelUnlockTimer) window.clearTimeout(wheelUnlockTimer);
				unsubscribeNetworkProfile?.();
				unlockPageScroll();
				window.removeEventListener('keydown', handleKeydown);
				window.removeEventListener('resize', handleResize);
				window.visualViewport?.removeEventListener('resize', handleResize);
				window.removeEventListener('online', retryOnReconnect);
			});

				watch(() => [props.hash_id, route.query.ad_id, reelsStore.viewerKey], () => {
					if(skipNextRouteLoad) {
						skipNextRouteLoad = false;
						return;
					}
					loadInitial();
				});

			watch(() => posts.value[state.activeIndex]?.archiveKey, (key, previous) => {
				if(previous && !key) reelsStore.rememberActivePost(posts.value[state.activeIndex]);
			});

			watch(() => posts.value.length, (length, previousLength) => {
				let selectedIndex = state.activeIndex;
				const anchor = selectedPostId === null ? -1 : posts.value.findIndex(post => post.id === selectedPostId);
				if(anchor >= 0 && anchor !== selectedIndex) {
					selectedIndex = anchor;
					state.activeIndex = anchor;
					nextTick(() => {
						if(state.activeIndex === anchor && scrollerRef.value) scrollerRef.value.scrollTop = anchor * scrollerRef.value.clientHeight;
					});
				}
				if(tailWaitStartedAt && state.activeIndex === previousLength && length > previousLength) {
					const waitStartedAt = tailWaitStartedAt;
					tailWaitStartedAt = 0;
					queueMetric('reel_next_slot_wait_ms', performance.now() - waitStartedAt, { category: 'explore' });
					const target = posts.value[state.activeIndex];
					if(target && target.type !== 'ad') {
						swipePlayback = { id: target.id, startedAt: waitStartedAt, timeout: window.setTimeout(finishSwipePlayback, 10_000) };
					}
					selectedPostId = target?.id ?? null;
					rememberSeenReel(target);
				} else {
					state.activeIndex = Math.max(0, Math.min(state.activeIndex, Math.max(0, length - 1 + Number(hasTailSlot.value))));
				}
				warmPlaybackWindow();
				nextTick(() => {
					const scroller = scrollerRef.value;
					if(scroller && selectedIndex === state.activeIndex && length > previousLength) {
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
				state: state,
				posts: posts,
				visibleWindow: visibleWindow,
				visiblePosts: visiblePosts,
				virtualTopSpacerPx: virtualTopSpacerPx,
				virtualBottomSpacerPx: virtualBottomSpacerPx,
				showInitialLoader: showInitialLoader,
				showRetryLoadMore: showRetryLoadMore,
				hasPendingRefresh: hasPendingRefresh,
				applyPendingRefresh: applyPendingRefresh,
				scrollerRef: scrollerRef,
				reelsStore: reelsStore,
				nearRadius: nearRadius,
				handleReelInteraction: handleReelInteraction,
				hideSponsoredAd: hideSponsoredAd,
				handleScroll: handleScroll,
				handleWheel: handleWheel,
				canGoPrevious: canGoPrevious,
				canGoNext: canGoNext,
				goPrevious: goPrevious,
				goNext: goNext,
				retryFeed: retryFeed,
				refreshReels: refreshReels,
				pullDistance: pullDistance,
				isPulling: isPulling,
				isPullRefreshing: isPullRefreshing,
				handlePullStart: handlePullStart,
				handlePullMove: handlePullMove,
				handlePullEnd: handlePullEnd,
				cancelPull: cancelPull,
				closeReels: closeReels
			};
		},
		components: {
			PullToRefreshIndicator: PullToRefreshIndicator,
			ReelItem: ReelItem,
			SponsoredReel: SponsoredReel,
			SvgIcon: SvgIcon
		}
	});
</script>

<style scoped>
@media (max-width: 1180px), (max-height: 560px) {
	.reels-desktop-heading { left: 12px; top: 8px; }
	.reels-desktop-heading > div > p:last-child { display: none; }
	.reels-desktop-refresh { right: 60px; top: 8px; }
	.reels-desktop-close { right: 8px; top: 8px; }
	.reels-desktop-navigation { right: 12px; gap: 8px; }
	.reels-desktop-navigation button { width: 44px; height: 44px; }
}
@media (max-width: 560px) {
	.reels-desktop-navigation { right: 2px; }
}
</style>
