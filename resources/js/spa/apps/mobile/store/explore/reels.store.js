import { defineStore } from 'pinia';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
import { readCache, writeCache } from '@/kernel/services/cache/index.js';
import { defaultFeedMeta, extractFeedMeta, mergeProtectedTail } from '@/kernel/services/feed-session/index.js';
import { prioritizeReelsByRecentSignals, recordReelInteractionSignal } from '@/kernel/services/feed-session/reels-session-signals.js';
import { prefetchReelsPlaybackWindow } from '@/kernel/services/media-prefetch/index.js';
import { normalizeReelPlaybackState } from '@/kernel/services/media/reel-playback-handoff.js';
import { createPreparedReelsCache, mergePreparedReels } from '@/kernel/services/feed-session/prepared-reels.js';
import { getNetworkProfileSnapshot } from '@/kernel/services/network/index.js';
import { queueMetric } from '@/kernel/services/performance/index.js';
import { colibriEventBus } from '@/kernel/events/bus/index.js';
import { requestNextReelsPage } from '@/kernel/services/feed-session/reels-pagination.js';
import { dedupeReelsRequest, reelsRequestKey } from '@/kernel/services/feed-session/reels-request-dedup.js';
import { readReelCheckpoint, readReelHistory, rememberReel, reelIds, reelResumeFilter } from '@/kernel/services/feed-session/reels-resume.js';
import { useAuthStore } from '@M/store/auth/auth.store.js';

const reelsCacheLimit = 20;
const reelsCacheTtl = 1000 * 60 * 60 * 24;
const preparedSessionTtl = 60_000;
const reelsPerPage = 30;
const preparedPages = createPreparedReelsCache();
const observedStores = new WeakSet();
const compactReelsEnabled = () => config('features.reels_compact_feed.enabled', false);
const continuousReelsEnabled = () => compactReelsEnabled() || config('features.reels_smooth_playback.enabled', false);

const createAbortError = () => {
	const error = new Error('Request aborted');
	error.name = 'AbortError';
	return error;
};

const isRetryableReelsError = (error) => {
	const status = Number(error?.response?.status || 0);
	return ! status || [408, 425, 429, 500, 502, 503, 504].includes(status);
};

const requestReelsWithRetry = async (request, attempts = 2, signal = null) => {
	let lastError;

	for(let attempt = 0; attempt <= attempts; attempt++) {
		try {
			if(signal?.aborted) throw createAbortError();
			return await request();
		}
		catch(error) {
			lastError = error;
			if(signal?.aborted || error?.name === 'AbortError') throw error;
			if(! isRetryableReelsError(error) || attempt === attempts) throw error;
			await new Promise((resolve) => window.setTimeout(resolve, 250 * (attempt + 1)));
		}
	}

	throw lastError;
};

const normalizeSeedHash = function(seedHashId = '') {
	return String(seedHashId || '').trim().slice(0, 80);
};

const createFeedSessionId = function() {
	return `reels-${Date.now()}-${Math.random().toString(36).slice(2)}`;
};

const getExploreReelsCacheKey = function(seedHashId = '') {
	const authStore = useAuthStore();
	const seed = normalizeSeedHash(seedHashId) || 'default';

	return `colibri.mobile.explore.reels.first_page.v1.${authStore.userData?.id || 'guest'}.${seed}`;
};

const getExploreReelsViewerKey = function() {
	const authStore = useAuthStore();

	return authStore.userData?.id ? `user:${authStore.userData.id}` : 'guest';
};

const preparedKey = (seed = '') => `${getExploreReelsViewerKey()}:${Number(compactReelsEnabled())}:${Number(continuousReelsEnabled())}:${normalizeSeedHash(seed)}`;

const prioritizeIncomingPosts = function(posts = [], seedHashId = '') {
	const organicPosts = posts.filter((postData) => postData?.type !== 'ad');
	const prioritizedOrganicPosts = prioritizeReelsByRecentSignals(organicPosts, {
		viewerKey: getExploreReelsViewerKey(),
		seedHashId: normalizeSeedHash(seedHashId),
		minimumFresh: 14
	});
	let organicIndex = 0;

	return posts.map((postData) => postData?.type === 'ad'
		? postData
		: (prioritizedOrganicPosts[organicIndex++] || postData));
};

const buildWarmRequestFilter = function(seedHashId = '', refreshReason = 'warm', seedFirst = false) {
	return {
		page: 1,
		type: 'reels',
		reels_fast_start: 1,
		reels_continuation: continuousReelsEnabled() ? 1 : 0,
		reels_compact: compactReelsEnabled() ? 1 : 0,
		reels_seed_first: seedFirst ? 1 : 0,
		session_id: createFeedSessionId(),
		refresh_reason: refreshReason,
		seed_hash_id: normalizeSeedHash(seedHashId)
	};
};

const useExploreReelsStore = defineStore('mobile_explore_reels_store', {
	deleteAware: true,
	state: function() {
		const cachedPosts = readCache(getExploreReelsCacheKey(), [], reelsCacheTtl).filter(post => post.type !== 'ad');

		return {
			posts: cachedPosts,
			viewerKey: getExploreReelsViewerKey(),
			pageRequest: null,
			preparedSessionAt: 0,
			feedSessionId: createFeedSessionId(),
			refreshReason: 'initial',
			routeSeedHashId: '',
			seenReelHistory: readReelHistory(getExploreReelsViewerKey()),
			feedMeta: {
				...defaultFeedMeta,
				feedFamily: 'reels'
			},
			swipeCount: 0,
			refreshRequestId: 0,
			refreshInProgress: false,
			pendingSessionId: '',
			pendingProtectedUntilIndex: -1,
			lastTailRerankAt: 0,
			isTailReranking: false,
			pageLoadError: false,
			directSponsoredEntry: false,
			entryPostHashId: '',
			playbackHandoff: null,
			entryPageRequest: null,
			entryPagePending: false,
			requestController: null,
			filter: {
				page: 1,
				seed_hash_id: '',
				sponsored_ad_id: 0
			}
		};
	},
	actions: {
		syncViewerScope: function() {
			if(typeof window !== 'undefined' && !observedStores.has(this)) {
				observedStores.add(this);
				window.addEventListener('zulors:account-scope-changed', () => this.syncViewerScope());
				window.addEventListener('zulors:recommendations-invalidated', (event) => {
					preparedPages.clear();
					this.preparedSessionAt = 0;
					if(event.detail?.userId) {
						this.posts = this.posts.filter(post => Number(post.relations?.user?.id) !== Number(event.detail.userId));
						this.persistFirstPage();
					}
				});
				colibriEventBus.on('timeline:post-deleted', () => {
					preparedPages.clear();
					this.preparedSessionAt = 0;
				});
			}

			const viewerKey = getExploreReelsViewerKey();
			if(viewerKey === this.viewerKey) return;
			preparedPages.clear();
			this.viewerKey = viewerKey;
			this.seenReelHistory = readReelHistory(viewerKey);
			this.reset('', false);
		},
		initialLoad: async function(seedHashId = '', sponsoredAdId = 0, options = {}) {
			this.syncViewerScope();
			const nextSeedHashId = normalizeSeedHash(seedHashId);
			const nextSponsoredAdId = Math.max(0, Number(sponsoredAdId) || 0);

			if(nextSponsoredAdId > 0) {
				this.reset(nextSeedHashId, false);
				this.filter.sponsored_ad_id = nextSponsoredAdId;
				this.directSponsoredEntry = true;
				await this.refreshFirstPage({ refreshReason: 'sponsored_entry' }).finally(() => {
					this.filter.sponsored_ad_id = 0;
					this.directSponsoredEntry = false;
				});

				return;
			}

			if(this.routeSeedHashId !== nextSeedHashId) {
				this.reset(nextSeedHashId);
			}

			const entryPostId = this.entryPostHashId;
			if(entryPostId && this.posts.length) {
				this.entryPostHashId = '';
				if(this.feedMeta.sessionId) return;
				this.loadEntryPage(entryPostId).catch(() => {});
				return;
			}

			if(this.feedMeta.reelsStableSession && this.posts.length && !this.entryPagePending && this.feedMeta.reelsCompact === compactReelsEnabled()) return;
			const checkpoint = options.resumeCheckpoint;
			if(checkpoint?.post?.hash_id && !this.feedMeta.sessionId) {
				this.filter.seed_hash_id = checkpoint.post.hash_id;
				this.posts = [checkpoint.post];
				this.loadEntryPage(checkpoint.postId).catch(() => {});
				return;
			}
			const prepared = preparedPages.take(preparedKey(nextSeedHashId));
			if(prepared) {
				this.adoptPreparedPage(prepared);
				return;
			}

			if(!this.posts.length) this.hydrateCachedFirstPage();
			const request = this.loadEntryPage(options.activePostId);
			if(this.posts.length) {
				request.catch(() => {});
				return;
			}
			await request;
		},
		reset: function(seedHashId = '', hydrateCache = true) {
			this.routeSeedHashId = normalizeSeedHash(seedHashId);
			this.filter = {
				page: 1,
				seed_hash_id: normalizeSeedHash(seedHashId),
				sponsored_ad_id: 0
			};
			this.directSponsoredEntry = false;
			this.preparedSessionAt = 0;
			this.entryPostHashId = '';
			this.playbackHandoff = null;

			this.startFeedSession('initial');
			this.feedMeta = { ...defaultFeedMeta, feedFamily: 'reels' };
			this.swipeCount = 0;
			this.lastTailRerankAt = 0;
			this.pendingSessionId = '';
			this.pendingProtectedUntilIndex = -1;
			this.isTailReranking = false;
			this.pageLoadError = false;

			if(! hydrateCache || ! this.hydrateCachedFirstPage()) {
				this.posts = [];
			}
		},
		primeWithPost: function(postData, playbackState = {}) {
			this.syncViewerScope();
			const seedHashId = normalizeSeedHash(postData?.hash_id);

			if(! seedHashId || ! postData?.id) {
				return false;
			}

			const prepared = preparedPages.take(preparedKey(seedHashId));
			const fallback = preparedPages.peek(preparedKey())?.data?.data
				|| (Date.now() - this.preparedSessionAt < preparedSessionTtl ? this.posts : []);
			const reuseSession = !prepared && this.filter.seed_hash_id === seedHashId && this.feedMeta.sessionId && this.feedMeta.reelsCompact === compactReelsEnabled()
				&& Date.now() - this.preparedSessionAt < preparedSessionTtl && !this.directSponsoredEntry;
			if(!reuseSession) {
				this.reset(seedHashId, false);
				this.posts = mergePreparedReels([postData], fallback.filter(post => post.type !== 'ad').slice(0, 5));
				if(prepared) this.adoptPreparedPage(prepared, postData);
			}
			queueMetric('reel_prefetch_hit', Number(Boolean(prepared || reuseSession)), { category: 'explore' });
			this.entryPostHashId = seedHashId;
			const mediaId = playbackState?.mediaId || postData.relations?.media?.[0]?.id || null;
			this.playbackHandoff = {
				postId: postData.id,
				...normalizeReelPlaybackState(playbackState, mediaId),
			};
			prefetchReelsPlaybackWindow(this.posts, 0, { posterOnly: true });

			return true;
		},
		clearPlaybackHandoff: function(mediaId = null) {
			if(mediaId && this.playbackHandoff?.mediaId && this.playbackHandoff.mediaId != mediaId) {
				return false;
			}

			this.playbackHandoff = null;

			return true;
		},
		refreshFirstPage: async function(options = {}) {
			this.abortFeedRequest();
			const requestController = typeof AbortController !== 'undefined' ? new AbortController() : null;
			this.requestController = requestController;
			const requestId = ++this.refreshRequestId;
			const viewerKey = this.viewerKey;
			this.refreshInProgress = true;
			const sessionId = createFeedSessionId();
			const refreshReason = options.refreshReason || 'refresh';
			const matchedActiveIndex = options.activePostId
				? this.posts.findIndex((post) => String(post.id) === String(options.activePostId) || String(post.hash_id) === String(options.activePostId))
				: -1;
			const activeIndex = matchedActiveIndex >= 0
				? matchedActiveIndex
				: (this.posts.length ? Math.max(0, Math.min(this.posts.length - 1, Number(options.activeIndex || 0))) : -1);
			const protectedUntilIndex = activeIndex < 0 ? -1 : Math.min(this.posts.length - 1, activeIndex + 2);
			const filter = { ...this.requestFilter(), page: 1, session_id: sessionId, refresh_reason: refreshReason };
			delete filter.cursor;
			if(refreshReason === 'manual') {
				preparedPages.clear();
				// A successful manual refresh returns the viewer to the standard feed,
				// even when they entered through a direct Reel link.
				filter.seed_hash_id = '';
				const currentId = Number(options.activePostId || 0);
				const seenIds = Array.isArray(options.seenPostIds) ? options.seenPostIds : [];
				filter.refresh_current_id = Number.isSafeInteger(currentId) && currentId > 0 ? currentId : 0;
				filter.refresh_seen_ids = reelIds(seenIds).slice(-20);
				filter.reels_resume_ids = reelResumeFilter(this.seenReelHistory);
			}

			return await this.load(filter, { signal: requestController?.signal }).then((response) => {
				if(requestController?.signal?.aborted || requestId !== this.refreshRequestId || viewerKey !== getExploreReelsViewerKey()) return null;
				if(!Array.isArray(response?.data?.data)) throw new Error('Invalid Reels feed response.');
				const posts = prioritizeIncomingPosts(response.data.data, refreshReason === 'manual' ? '' : this.filter.seed_hash_id)
					.map((post) => ({ ...post, feed_session_id: sessionId }));
				if(! posts.length && this.posts.length && refreshReason === 'manual') return response;

				this.pageLoadError = false;
				if(refreshReason === 'manual') {
					this.posts = posts;
					this.feedSessionId = sessionId;
					this.refreshReason = refreshReason;
					this.filter.seed_hash_id = '';
					this.routeSeedHashId = '';
					this.entryPostHashId = '';
					this.entryPagePending = false;
					this.pendingSessionId = '';
					this.pendingProtectedUntilIndex = -1;
				}
				else if(protectedUntilIndex >= 0 && this.posts.length) {
					this.posts.forEach((post) => { post.feed_session_id ||= this.feedSessionId; });
					this.posts = mergeProtectedTail(this.posts, posts, {
						protectedUntilIndex,
						maxItems: Math.max(this.posts.length, posts.length + protectedUntilIndex + 1)
					});
					this.pendingSessionId = sessionId;
					this.pendingProtectedUntilIndex = protectedUntilIndex;
				}
				else {
					this.posts = posts;
					this.feedSessionId = sessionId;
					this.refreshReason = refreshReason;
					this.pendingSessionId = '';
					this.pendingProtectedUntilIndex = -1;
				}
				this.filter.page = 1;
				this.applyFeedMeta(response?.data?.meta, false);
				prefetchReelsPlaybackWindow(this.posts, Math.max(0, activeIndex), { posterOnly: true });
				this.persistFirstPage();

				return response;
			}).finally(() => {
				if(this.requestController === requestController) this.requestController = null;
				if(requestId === this.refreshRequestId) this.refreshInProgress = false;
			});
		},
		adoptPreparedPage: function(response, seedPost = null, preservePosts = false) {
			this.applyFeedMeta(response.data.meta);
			this.preparedSessionAt = Date.now();
			const sessionId = this.feedMeta.sessionId || this.feedSessionId;
			const received = this.feedMeta.reelsStableSession ? response.data.data : prioritizeIncomingPosts(response.data.data, this.filter.seed_hash_id);
			const incoming = received.map(post => ({ ...post, feed_session_id: sessionId }));
			const existing = seedPost ? [{ ...seedPost, feed_session_id: sessionId }] : (preservePosts ? this.posts.filter(post => post.type !== 'ad') : []);
			// A server response that omitted the requested seed must not reauthorize it.
			const seedAllowed = !this.filter.seed_hash_id || incoming.some(post => post.hash_id === this.filter.seed_hash_id);
			const incomingById = new Map(incoming.map(post => [String(post.id), post]));
			const retained = existing.filter(post => (seedAllowed || post.hash_id !== this.filter.seed_hash_id) && incomingById.has(String(post.id)))
				.map(post => incomingById.get(String(post.id)));
			this.posts = mergePreparedReels(retained, incoming);
			this.filter.page = 1;
			this.entryPagePending = false;
			this.pageLoadError = false;
			if(this.feedMeta.hasMore === null && !this.feedMeta.nextCursor) this.feedMeta.hasMore = false;
			this.persistFirstPage();
			prefetchReelsPlaybackWindow(this.posts, 0, { posterOnly: true });
		},
		loadEntryPage: function(activePostId) {
			if(this.entryPageRequest) return this.entryPageRequest;

			const generation = ++this.refreshRequestId;
			const viewer = this.viewerKey;
			const seed = this.filter.seed_hash_id;
			const key = preparedKey(seed);
			const startedAt = performance.now();
			this.entryPagePending = true;
			this.pageLoadError = false;
			const filter = buildWarmRequestFilter(seed, 'initial', !this.posts.length);
			if(this.seenReelHistory.length) filter.reels_resume_ids = reelResumeFilter(this.seenReelHistory);
			const promise = preparedPages.request(key, signal => this.load(filter, { signal }))
				.then(response => {
					if(!response || generation !== this.refreshRequestId || viewer !== getExploreReelsViewerKey()) return null;
					preparedPages.take(key);
					this.adoptPreparedPage(response, null, Boolean(seed && activePostId === seed));
					queueMetric('reel_feed_page_ms', performance.now() - startedAt, { category: 'explore' });
					return response;
				})
				.catch(error => {
					if(generation === this.refreshRequestId) this.pageLoadError = true;
					throw error;
				})
				.finally(() => {
					if(this.entryPageRequest === promise) this.entryPageRequest = null;
				});

			this.entryPageRequest = promise;
			return promise;
		},
		loadNextPage: function() {
			this.syncViewerScope();
			if(this.entryPageRequest) return this.entryPageRequest;
			if(this.entryPagePending) return this.loadEntryPage(this.filter.seed_hash_id);
			if(this.refreshInProgress) return Promise.resolve(null);
			if(this.pageRequest) return this.pageRequest;
			if(this.feedMeta.hasMore === false) return Promise.resolve(null);

			const promise = this.requestReelsPage().finally(() => {
				if(this.pageRequest === promise) this.pageRequest = null;
			});
			this.pageRequest = promise;
			return promise;
		},
		requestReelsPage: async function() {
			if(continuousReelsEnabled() && !this.feedMeta.sessionId && this.filter.page === 1) {
				return this.refreshFirstPage({ refreshReason: 'initial' });
			}

			this.abortFeedRequest();
			const requestController = typeof AbortController !== 'undefined' ? new AbortController() : null;
			this.requestController = requestController;
			const sessionId = this.pendingSessionId || this.feedSessionId;
			const viewerKey = this.viewerKey;
			try {
				return await requestNextReelsPage(this.filter.page, (nextPage) => {
					const nextFilter = {
						...this.requestFilter(nextPage),
						page: nextPage
					};
					return dedupeReelsRequest(reelsRequestKey(nextFilter, 'feed'), () => requestReelsWithRetry(() => colibriAPI().userTimeline().params({
						filter: nextFilter
					}).withSignal(requestController?.signal).getFrom('feed'), 2, requestController?.signal)).then((response) => {
						if(viewerKey !== getExploreReelsViewerKey() || sessionId !== (this.pendingSessionId || this.feedSessionId)) {
							throw createAbortError();
						}
						return response;
					});
				}, (nextPage, response) => {
					this.filter.page = nextPage;
					this.swipeCount = 0;
					this.pageLoadError = false;
					this.applyFeedMeta(response?.data?.meta, false);
				});
			}
			catch(error) {
				if(viewerKey !== getExploreReelsViewerKey() || requestController?.signal?.aborted || error?.name === 'AbortError' || error?.name === 'CanceledError' || error?.code === 'ERR_CANCELED') return null;
				if([409, 422].includes(error?.response?.status)) {
					try {
						return await this.recoverContinuation(viewerKey, requestController?.signal);
					}
					catch(recoveryError) {
						if(requestController?.signal?.aborted || viewerKey !== getExploreReelsViewerKey()) return null;
						this.pageLoadError = true;
						throw recoveryError;
					}
				}
				this.pageLoadError = true;
				throw error;
			}
			finally {
				if(this.requestController === requestController) this.requestController = null;
			}
		},
		recoverContinuation: async function(viewerKey, signal) {
			const sessionId = createFeedSessionId();
			const resumeIds = reelIds([...this.seenReelHistory, ...this.posts]);
			const response = await this.load({
				type: 'reels',
				reels_fast_start: 1,
				reels_continuation: continuousReelsEnabled() ? 1 : 0,
				reels_compact: compactReelsEnabled() ? 1 : 0,
				session_id: sessionId,
				page: 1,
				reels_resume_ids: reelResumeFilter(resumeIds),
				refresh_reason: 'resume',
			}, { signal });

			if(signal?.aborted || viewerKey !== getExploreReelsViewerKey()) return null;
			if(!Array.isArray(response?.data?.data)) throw new Error('Invalid Reels feed response.');
			this.pendingSessionId = '';
			this.pendingProtectedUntilIndex = -1;
			this.feedSessionId = sessionId;
			this.filter.seed_hash_id = '';
			this.filter.page = 1;
			this.pageLoadError = false;
			this.applyFeedMeta(response?.data?.meta);
			return response;
		},
		load: async function(filter = this.requestFilter(), options = {}) {
			const endpoint = Array.isArray(filter.reels_resume_ids) ? 'feed/reels/resume' : 'feed';
			return await dedupeReelsRequest(reelsRequestKey(filter, endpoint), () => requestReelsWithRetry(() => {
				const api = colibriAPI().userTimeline().withSignal(options.signal);
				return Array.isArray(filter.reels_resume_ids)
					? api.with({ filter }).sendTo('feed/reels/resume')
					: api.params({ filter }).getFrom('feed');
			}, 2, options.signal));
		},
		detachEntryPage: function() {
			if(this.entryPageRequest) {
				++this.refreshRequestId;
				this.entryPageRequest = null;
			}
		},
		abortFeedRequest: function() {
			this.requestController?.abort?.();
			this.requestController = null;
		},
		prepareHomeEntry: function(seedHashId) {
			this.syncViewerScope();
			const profile = getNetworkProfileSnapshot();
			if(this.filter.seed_hash_id === seedHashId && this.feedMeta.sessionId && this.feedMeta.reelsCompact === compactReelsEnabled() && Date.now() - this.preparedSessionAt < preparedSessionTtl) return;
			if(!compactReelsEnabled() || !seedHashId || profile.offline || profile.saveData || document.visibilityState === 'hidden') return;
			const key = preparedKey(seedHashId);
			const filter = buildWarmRequestFilter(seedHashId, 'warm');
			if(this.seenReelHistory.length) filter.reels_resume_ids = reelResumeFilter(this.seenReelHistory);
			preparedPages.schedule(key, signal => this.load(filter, { signal }).then(response => {
				if(!signal.aborted) prefetchReelsPlaybackWindow(response.data.data, 0, { posterOnly: false, upcomingOnly: true });
				return response;
			}));
		},
		prefetchFirstPage: async function(seedHashId = '', options = {}) {
			this.syncViewerScope();
			if(this.entryPagePending || this.refreshInProgress || this.entryPageRequest) return [];
			const profile = getNetworkProfileSnapshot();
			if(profile.offline || profile.saveData || document.visibilityState === 'hidden') return [];
			if(!compactReelsEnabled() && !options.force && readCache(getExploreReelsCacheKey(seedHashId), [], reelsCacheTtl).length) return [];
			const key = preparedKey(seedHashId);
			const filter = buildWarmRequestFilter(seedHashId, options.refreshReason || 'warm');
			if(this.seenReelHistory.length) filter.reels_resume_ids = reelResumeFilter(this.seenReelHistory);
			const response = await preparedPages.request(key, signal => this.load(filter, { signal }), {
				speculative: true, defaultSeed: !seedHashId
			}).catch(() => null);
			const posts = response?.data?.data || [];
			prefetchReelsPlaybackWindow(posts, 0, { posterOnly: true });
			return posts;
		},
		appendPosts: function(posts) {
			const prioritizedPosts = this.feedMeta.reelsStableSession ? posts : prioritizeIncomingPosts(posts, this.filter.seed_hash_id);
			const existingIds = new Set(this.posts.map(post => String(post.id)));
			const nextPosts = prioritizedPosts.filter(post => {
				const id = String(post.id);
				if(existingIds.has(id)) return false;
				existingIds.add(id);
				return true;
			});

			const sessionId = this.pendingSessionId || this.feedSessionId;
			this.posts = this.posts.concat(nextPosts.map(post => ({
				...post,
				feed_session_id: post.feed_session_id || sessionId,
			})));
			this.persistFirstPage();

			return nextPosts.length > 0;
		},
		removePost: function(postId) {
			const postIndex = this.posts.findIndex((item) => {
				return item.id == postId;
			});

			if(postIndex === -1) {
				return null;
			}

			const removedPost = this.posts[postIndex];

			this.posts.splice(postIndex, 1);
			this.persistFirstPage();

			return {
				index: postIndex,
				postData: removedPost
			};
		},
		restorePost: function(snapshot) {
			if(! snapshot?.postData) {
				return;
			}

			if(this.posts.some((item) => item.id == snapshot.postData.id)) {
				return;
			}

			this.posts.splice(Math.max(0, Math.min(snapshot.index ?? 0, this.posts.length)), 0, snapshot.postData);
			this.persistFirstPage();
		},
		applyFeedbackSuppression: function(postId, refreshReason = 'feedback') {
			preparedPages.clear();
			this.preparedSessionAt = 0;
			const removed = this.removePost(postId);
			const snapshot = {
				...(removed || {}),
				feedSessionId: this.feedSessionId,
				refreshReason: this.refreshReason,
				page: this.filter.page
			};

			if(!this.feedMeta.reelsStableSession) {
				this.startFeedSession(refreshReason);
				this.filter.page = Math.max(1, Math.ceil(this.posts.length / reelsPerPage));
			}

			return snapshot;
		},
		rollbackFeedbackSuppression: function(snapshot) {
			if(! snapshot) {
				return;
			}

			if(!this.feedMeta.reelsStableSession) {
				this.feedSessionId = snapshot.feedSessionId || this.feedSessionId;
				this.refreshReason = snapshot.refreshReason || this.refreshReason;
				this.filter.page = snapshot.page || 1;
			}
			this.restorePost(snapshot);
		},
		updatePost: function(postData) {
			const postIndex = this.posts.findIndex((item) => {
				return item.id == postData.id;
			});

			if(postIndex !== -1) {
				this.posts.splice(postIndex, 1, postData);
				this.persistFirstPage();
			}
		},
		updateCommentCount: function(postId, count) {
			const postItem = this.posts.find((item) => {
				return item.id == postId;
			});

			if(postItem) {
				if(postItem.archiveKey) postItem.pendingUpdates = { ...postItem.pendingUpdates, comments_count: count };
				else postItem.comments_count = count;
				this.persistFirstPage();
			}
		},
		hydrateCachedFirstPage: function() {
			const cachedPosts = prioritizeIncomingPosts(
				readCache(getExploreReelsCacheKey(this.filter.seed_hash_id), [], reelsCacheTtl).filter(post => post.type !== 'ad'),
				this.filter.seed_hash_id
			);

			if(cachedPosts.length) {
				this.posts = cachedPosts;
				prefetchReelsPlaybackWindow(cachedPosts, 0, { posterOnly: true });

				return true;
			}

			return false;
		},
		persistFirstPage: function() {
			if(this.filter.page !== 1 || this.directSponsoredEntry) {
				return;
			}

			writeCache(getExploreReelsCacheKey(this.filter.seed_hash_id), this.posts.filter(post => post.type !== 'ad').slice(0, reelsCacheLimit));
		},
		getCheckpoint: function(seed = this.routeSeedHashId) {
			return readReelCheckpoint(this.viewerKey, normalizeSeedHash(seed));
		},
		rememberActivePost: function(post, seed = this.routeSeedHashId) {
			this.seenReelHistory = rememberReel(this.viewerKey, normalizeSeedHash(seed), post, this.seenReelHistory);
		},
		recordSwipe: function() {
			this.swipeCount += 1;
		},
		recordInteractionSignal: function(signal) {
			const normalizedSignal = recordReelInteractionSignal(signal, {
				viewerKey: getExploreReelsViewerKey()
			});

			if(! normalizedSignal) {
				return null;
			}

			this.swipeCount += Math.max(0.5, Number(normalizedSignal.rerankWeight || 0));

			return normalizedSignal;
		},
		maybeRerankTail: async function(options = {}) {
			const protectedRadius = Math.max(0, Number(options.protectedRadius ?? 2));
			const activeIndex = Math.max(0, Number(options.activeIndex || 0));
			const threshold = Math.max(1, Number(options.threshold || 4));
			const minIntervalMs = Math.max(1000, Number(options.minIntervalMs || 2500));
			const now = Date.now();

			if(
				this.feedMeta.reelsStableSession
				|| ! this.feedMeta.reRankAllowed
				|| this.refreshInProgress
				|| this.isTailReranking
				|| this.swipeCount < threshold
				|| (now - this.lastTailRerankAt) < minIntervalMs
				|| this.posts.length <= (activeIndex + protectedRadius + 1)
			) {
				return this.posts;
			}

			this.isTailReranking = true;
			this.lastTailRerankAt = now;
			this.swipeCount = 0;
			const requestId = this.refreshRequestId;
			const sessionId = createFeedSessionId();

			try {
				const response = await colibriAPI().userTimeline().params({
					filter: {
						page: 1,
						type: 'reels',
						session_id: sessionId,
						refresh_reason: 'rerank',
						seed_hash_id: this.filter.seed_hash_id
					}
				}).getFrom('feed');
				const incomingPosts = prioritizeIncomingPosts(
					Array.isArray(response?.data?.data) ? response.data.data : [],
					this.filter.seed_hash_id
				).map((post) => ({ ...post, feed_session_id: sessionId }));

				if(! incomingPosts.length || requestId !== this.refreshRequestId) {
					return this.posts;
				}

				this.applyFeedMeta(response?.data?.meta, false);
				this.posts.forEach((post) => { post.feed_session_id ||= this.feedSessionId; });
				this.posts = mergeProtectedTail(this.posts, incomingPosts, {
					protectedUntilIndex: activeIndex + protectedRadius,
					maxItems: Math.max(this.posts.length, incomingPosts.length)
				});
				this.pendingSessionId = sessionId;
				this.pendingProtectedUntilIndex = activeIndex + protectedRadius;
				prefetchReelsPlaybackWindow(this.posts, activeIndex, { posterOnly: true });
				this.persistFirstPage();

				return this.posts;
			}
			catch (error) {
				return this.posts;
			}
			finally {
				this.isTailReranking = false;
			}
		},
		startFeedSession: function(refreshReason = 'refresh') {
			this.abortFeedRequest();
			this.pageRequest = null;
			this.entryPageRequest = null;
			this.entryPagePending = false;
			++this.refreshRequestId;
			this.refreshInProgress = false;
			this.feedSessionId = createFeedSessionId();
			this.refreshReason = refreshReason;
			this.pendingSessionId = '';
			this.pendingProtectedUntilIndex = -1;
		},
		activatePendingSession: function(activeIndex) {
			if(! this.pendingSessionId || activeIndex <= this.pendingProtectedUntilIndex) return;
			this.feedSessionId = this.pendingSessionId;
			this.refreshReason = 'refresh';
			this.pendingSessionId = '';
			this.pendingProtectedUntilIndex = -1;
		},
		applyFeedMeta: function(meta, replaceSessionId = true) {
			this.feedMeta = extractFeedMeta(meta, this.feedMeta);

			if(replaceSessionId && this.feedMeta.sessionId) {
				this.feedSessionId = this.feedMeta.sessionId;
			}

			return this.feedMeta;
		},
		requestFilter: function(page = this.filter.page) {
			const filter = {
				page,
				type: 'reels',
				reels_fast_start: 1,
				reels_continuation: (page > 1 ? this.feedMeta.reelsContinuation : continuousReelsEnabled()) ? 1 : 0,
				reels_compact: (page > 1 ? this.feedMeta.reelsCompact : compactReelsEnabled()) ? 1 : 0,
				reels_seed_first: !this.posts.length ? 1 : 0,
				session_id: this.pendingSessionId || this.feedSessionId,
				refresh_reason: this.refreshReason,
				reels_rerank: Number(this.swipeCount >= 4),
				seed_hash_id: this.filter.seed_hash_id
			};

			if(page > 1 && this.feedMeta.nextCursor) filter.cursor = this.feedMeta.nextCursor;

			if(page === 1 && this.filter.sponsored_ad_id > 0) {
				filter.sponsored_ad_id = this.filter.sponsored_ad_id;
			}

			return filter;
		}
	}
});

export { useExploreReelsStore };
