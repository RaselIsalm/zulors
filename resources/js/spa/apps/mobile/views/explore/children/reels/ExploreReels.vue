<template>
	<div ref="swipeSurfaceRef" class="mobile-reels-viewport relative overflow-hidden bg-black text-white">
		<div class="mobile-safe-overlay-top pointer-events-none absolute inset-x-0 top-0 z-40 bg-gradient-to-b from-black/90 via-black/55 to-transparent transition-transform duration-300 will-change-transform"
			v-bind:class="{ '-translate-y-full': isHeaderHidden }">
			<div class="pointer-events-auto flex h-11 items-center px-2">
				<button type="button" v-on:click="goBack" class="size-10 rounded-full inline-flex-center text-white hover:bg-white/10">
					<SvgIcon name="arrow-left" type="solid" classes="size-6"></SvgIcon>
				</button>
				<div class="flex-1 text-center text-par-l font-bold">
					{{ $t('labels.reels') }}
				</div>
			<button type="button" v-on:click="refreshReels" v-bind:disabled="state.isRefreshing" class="size-10 inline-flex-center text-white disabled:opacity-50" aria-label="Refresh Reels">
				<SvgIcon name="refresh-cw-04" type="line" classes="size-5"></SvgIcon>
			</button>
			</div>
			<div class="pointer-events-auto">
				<ExploreTabs surface="dark"></ExploreTabs>
			</div>
			<button
				v-if="hasPendingRefresh"
				type="button"
				class="pointer-events-auto absolute left-1/2 top-20 -translate-x-1/2 rounded-full bg-white/15 px-4 py-1.5 text-cap-l font-semibold text-white backdrop-blur"
				v-on:click="applyPendingRefresh"
			>
				{{ $t('labels.new_posts') }}
			</button>
		</div>

		<div v-if="showInitialLoader" class="size-full inline-flex-center">
			<div class="colibri-primary-animation"></div>
		</div>

		<div v-else-if="posts.length"
			ref="scrollerRef"
			v-on:scroll.passive="handleScroll"
			v-on:touchstart.passive="handlePullStart"
			v-on:touchend.passive="handlePullEnd"
		class="h-full overflow-y-auto snap-y snap-mandatory overscroll-contain reels-scrollbar">
			<div class="snap-none" v-bind:style="{ height: `${virtualTopSpacerPx}px` }"></div>
			<template v-for="(postData, index) in visiblePosts" v-bind:key="postData.id">
				<SponsoredReel
					v-if="postData.type === 'ad'"
					v-bind:adData="postData.ad"
					v-bind:active="activeIndex === (visibleWindow.start + index)"
						v-on:hide="hideSponsoredAd(postData)"
				></SponsoredReel>
				<ReelItem
					v-else
					v-bind:postData="postData"
					v-bind:active="activeIndex === (visibleWindow.start + index)"
					v-bind:isNear="Math.abs(activeIndex - (visibleWindow.start + index)) <= nearRadius"
					v-bind:isNext="(visibleWindow.start + index) === activeIndex + 1"
					v-bind:distanceFromActive="Math.abs(activeIndex - (visibleWindow.start + index))"
					v-bind:position="visibleWindow.start + index + 1"
					v-bind:feedSessionId="postData.feed_session_id || feedSessionId"
					v-on:interaction="handleReelInteraction"
				></ReelItem>
			</template>
			<div class="snap-none" v-bind:style="{ height: `${virtualBottomSpacerPx}px` }"></div>

			<div v-if="state.isLoadingContent" class="h-24 inline-flex-center text-white/70">
				<div class="colibri-primary-animation"></div>
			</div>
			<div v-else-if="showRetryLoadMore" class="h-24 inline-flex-center">
				<button type="button" class="rounded-full bg-white/15 px-5 py-2 text-par-s text-white" v-on:click="retryFeed">
					{{ $t('labels.retry') }}
				</button>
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
	import { getNetworkProfileSnapshot, subscribeNetworkProfile } from '@/kernel/services/network/index.js';
	import { prefetchReelsPlaybackWindow } from '@/kernel/services/media-prefetch/index.js';
	import { useExploreReelsStore } from '@M/store/explore/reels.store.js';
	import { mobileExploreSwipeSequence, useSwipeRouteNavigation } from '@/kernel/vue/composables/swipe-route-navigation/index.js';
	import { useAutoHideHeader } from '@M/core/services/auto-hide-header.js';

	import ReelItem from '@M/components/reels/ReelItem.vue';
	import SponsoredReel from '@M/components/reels/SponsoredReel.vue';
	import ExploreTabs from '@M/views/explore/parts/ExploreTabs.vue';
	import SvgIcon from '@/kernel/vue/components/icons/SvgIcon.vue';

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
				isRefreshing: false
			});

			let scrollFrame = null;
			let pullStart = null;
			let unsubscribeNetworkProfile = null;
			let resumeRefreshTimer = null;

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
				prefetchReelsPlaybackWindow(posts.value, activeIndex.value);
			};

			const reelsLifecycleKey = 'zulors.reels.lifecycle.v1';
			const currentFeedKey = () => `${props.hash_id || 'default'}:${route.query.ad_id || ''}`;
			const saveReelsPosition = () => {
				const activePost = posts.value[activeIndex.value];
				if(! activePost) return;

				try {
					window.localStorage.setItem(reelsLifecycleKey, JSON.stringify({
						feedKey: currentFeedKey(),
						postId: String(activePost.hash_id || activePost.id || ''),
						index: activeIndex.value,
						savedAt: Date.now(),
					}));
				}
				catch(error) {}
			};

			const getSavedReelsPosition = () => {
				try {
					const saved = JSON.parse(window.localStorage.getItem(reelsLifecycleKey) || 'null');
					if(! saved || saved.feedKey !== currentFeedKey() || Date.now() - Number(saved.savedAt || 0) > 1000 * 60 * 60 * 24) return null;
					return saved;
				}
				catch(error) {
					return null;
				}
			};

			const updateActiveIndex = () => {
				const scroller = scrollerRef.value;

				if(! scroller || ! scroller.clientHeight) {
					activeIndex.value = 0;
					syncViewportHeight();
					warmPlaybackWindow();
					return;
				}

				syncViewportHeight();
				const nextIndex = Math.max(0, Math.min(posts.value.length - 1, Math.round(scroller.scrollTop / scroller.clientHeight)));

				if(activeIndex.value === nextIndex) {
					return;
				}

				activeIndex.value = nextIndex;
				reelsStore.activatePendingSession(nextIndex);
				saveReelsPosition();
				reelsStore.recordSwipe();
				reelsStore.maybeRerankTail({
					activeIndex: nextIndex
				}).catch(() => {});
				warmPlaybackWindow();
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

				if(! scroller || state.isLoadingContent || state.noMoreContent || ! posts.value.length || (showRetryLoadMore.value && ! force)) {
					return;
				}

				const remaining = scroller.scrollHeight - (scroller.scrollTop + scroller.clientHeight);
				const lookaheadScreens = ['slow', 'very_slow'].includes(state.networkProfile.profile) ? 8 : 5;

				if(! force && remaining > scroller.clientHeight * lookaheadScreens) {
					return;
				}

				state.isLoadingContent = true;
				state.loadMoreFailed = false;

				try {
					const response = await reelsStore.loadNextPage();
					if(! response) return;
					const newPosts = Array.isArray(response?.data?.data) ? response.data.data : [];
					state.noMoreContent = newPosts.length === 0;

					if(newPosts.length) {
						reelsStore.appendPosts(newPosts);
						warmPlaybackWindow();
					}
				}
				catch(error) {
					state.loadMoreFailed = true;
				}
				finally {
					state.isLoadingContent = false;
				}
			};

			const retryFeed = async () => {
				if(! posts.value.length) {
					await loadReels();
					return;
				}

				await maybeLoadMore(true);
			};

			const refreshReels = async () => {
				if(state.isRefreshing) return;
				state.isRefreshing = true;
				try {
					const activePost = posts.value[activeIndex.value];
					await reelsStore.refreshFirstPage({
						refreshReason: 'manual',
						activeIndex: activeIndex.value,
						activePostId: activePost?.hash_id || activePost?.id
					});
				}
				finally {
					state.isRefreshing = false;
				}
			};

			const applyPendingRefresh = () => {
				if(! hasPendingRefresh.value) return;

				reelsStore.activatePendingSession(activeIndex.value + 3);
			};

			const refreshOnResume = () => {
				if(document.visibilityState === 'hidden' || ! posts.value.length) return;

				if(resumeRefreshTimer) window.clearTimeout(resumeRefreshTimer);
				resumeRefreshTimer = window.setTimeout(() => {
					resumeRefreshTimer = null;
					const activePost = posts.value[activeIndex.value];
					reelsStore.refreshFirstPage({
						refreshReason: 'resume',
						activeIndex: activeIndex.value,
						activePostId: activePost?.hash_id || activePost?.id
					}).catch(() => {});
				}, 120);
			};

			const handlePullStart = (event) => {
				pullStart = scrollerRef.value?.scrollTop <= 2 && event.touches.length === 1
					? { x: event.touches[0].clientX, y: event.touches[0].clientY }
					: null;
			};

			const handlePullEnd = (event) => {
				if(! pullStart || event.changedTouches.length !== 1) return;
				const deltaX = event.changedTouches[0].clientX - pullStart.x;
				const deltaY = event.changedTouches[0].clientY - pullStart.y;
				pullStart = null;
				if(deltaY > 80 && Math.abs(deltaX) < 40 && scrollerRef.value?.scrollTop <= 2) {
					refreshReels().catch(() => {});
				}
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
				state.isLoading = true;
				state.noMoreContent = false;
				state.initialLoadFailed = false;
				state.loadMoreFailed = false;
				activeIndex.value = 0;

				try {
					await reelsStore.initialLoad(props.hash_id, route.query.ad_id, {
						activePostId: getSavedReelsPosition()?.postId
					});
				}
				catch(error) {
					// A cached/seeded post remains playable while an expired session or
					// transient feed request recovers in the background.
					state.initialLoadFailed = ! reelsStore.posts.length;
				}
				finally {
					state.isLoading = false;

					nextTick(() => {
						if(scrollerRef.value) {
							const saved = getSavedReelsPosition();
							const restoredIndex = saved
								? Math.max(0, posts.value.findIndex((post) => String(post.hash_id || post.id || '') === saved.postId))
								: 0;
							activeIndex.value = restoredIndex;
							scrollerRef.value.scrollTop = restoredIndex * scrollerRef.value.clientHeight;
						}

						updateActiveIndex();
						saveReelsPosition();
						warmPlaybackWindow();
					});
				}
				};

			const handleResize = () => {
				syncViewportHeight();
				updateActiveIndex();
			};

				onMounted(async () => {
					unsubscribeNetworkProfile = subscribeNetworkProfile((networkProfile) => {
					state.networkProfile = networkProfile;
					syncViewportHeight();
					warmPlaybackWindow();
				});

					await loadReels();
					document.addEventListener('visibilitychange', refreshOnResume);
					window.addEventListener('pageshow', refreshOnResume);
					window.addEventListener('zulors:app-resume', refreshOnResume);
				window.addEventListener('resize', handleResize);
			});

			onUnmounted(() => {
				document.removeEventListener('visibilitychange', refreshOnResume);
				window.removeEventListener('pageshow', refreshOnResume);
				window.removeEventListener('zulors:app-resume', refreshOnResume);
				if(resumeRefreshTimer) window.clearTimeout(resumeRefreshTimer);
				unsubscribeNetworkProfile?.();
				window.removeEventListener('resize', handleResize);

				if(scrollFrame) {
					cancelAnimationFrame(scrollFrame);
				}
			});

				watch(() => [props.hash_id, route.query.ad_id], async () => {
					await loadReels();
				});

				watch(() => posts.value.length, () => {
					activeIndex.value = Math.max(0, Math.min(activeIndex.value, Math.max(0, posts.value.length - 1)));
					warmPlaybackWindow();

					nextTick(() => {
						updateActiveIndex();
						maybeLoadMore();
					});
				});

			return {
				isHeaderHidden,
				state: state,
				posts: posts,
				showInitialLoader: showInitialLoader,
				showRetryLoadMore: showRetryLoadMore,
				hasPendingRefresh: hasPendingRefresh,
				applyPendingRefresh: applyPendingRefresh,
				retryFeed: retryFeed,
				refreshReels: refreshReels,
				handlePullStart: handlePullStart,
				handlePullEnd: handlePullEnd,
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
