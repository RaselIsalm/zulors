import { saveShellSnapshot } from '@/kernel/services/packaged-shell/cache.js';
import { defineStore } from 'pinia';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
import { readLocalFirstSnapshot } from '@/kernel/services/cache/index.js';
import {
    buildFeedValidatorHeaders,
    evictViewerFeedSnapshots,
    feedSnapshotIdbLimit,
    feedSnapshotMaxAgeMs,
    feedSnapshotStaleAfterMs,
    isAuthCachePurgeError,
    isNotModifiedResponse,
    filterSeenFeedPosts,
    readFeedSnapshot,
    readFeedSnapshotSync,
    responseEtag,
    responseSnapshotHash,
    writeFeedSnapshot,
    writeFeedResponseSnapshot,
} from '@/kernel/services/cache/feed-cache.js';
import { defaultFeedMeta, extractFeedMeta } from '@/kernel/services/feed-session/index.js';
import { coalesceFirstPageRequest } from '@/kernel/services/feed/first-page-request.js';
import { fetchStartupFeedPage, takeStartupFeedPrefetch } from '@/kernel/services/feed/startup-prefetch.js';
import { prefetchTimelineMedia, warmHomeFeedMedia } from '@/kernel/services/media-prefetch/index.js';
import { queueMetric } from '@/kernel/services/performance/index.js';
import { useAuthStore } from '@M/store/auth/auth.store.js';

const isOptimisticPost = function(postData) {
    return Boolean(postData?.meta?.is_optimistic);
};

const getTimelineCacheKey = function() {
    return `colibri.mobile.timeline.public_feed.first_page.v3.${getBootAuthUserId() || 'guest'}.${typeof window !== 'undefined' ? window.__zulorsBoot?.feedPolicyVersion || 'legacy' : 'legacy'}`;
};

const getPublicFeedCacheKey = function() {
    return `colibri.mobile.timeline.public_feed.first_page.shared.v2.${typeof window !== 'undefined' ? window.__zulorsBoot?.feedPolicyVersion || 'legacy' : 'legacy'}`;
};

const timelineCacheLimit = feedSnapshotIdbLimit;
const sharedFeedCacheTtl = 1000 * 60 * 20;
const sharedFeedCacheMaxAge = feedSnapshotMaxAgeMs;
const homeFeedStartupEnabled = () => config('features.home_feed_startup_v1.enabled', true);
let timelineScopeStore = null;
let timelineScopeEventsInstalled = false;
let activeTimelineViewerScope = null;

const createFeedSessionId = function() {
    return `feed-${Date.now()}-${Math.random().toString(36).slice(2)}`;
};

const getBootAuthUserId = function() {
    const authStore = useAuthStore();

    if(authStore.userData?.id) {
        return authStore.userData.id;
    }

    if(typeof window === 'undefined') {
        return null;
    }

    if(Object.prototype.hasOwnProperty.call(window.__zulorsBoot || {}, 'authUserId')) {
        return window.__zulorsBoot.authUserId;
    }

    return window.__zulorsBoot?.serverAuthUserId
        ?? window.__zulorsBoot?.cachedBootstrap?.auth?.user?.id
        ?? null;
};

const getFeedViewerKey = function() {
    const authUserId = getBootAuthUserId();

    return authUserId ? `user:${authUserId}` : 'guest';
};

const installTimelineScopeEvents = function(store) {
    timelineScopeStore = store;

    if(activeTimelineViewerScope === null) {
        activeTimelineViewerScope = getFeedViewerKey();
    }

    if(timelineScopeEventsInstalled || typeof window === 'undefined') {
        return;
    }

    timelineScopeEventsInstalled = true;
    window.addEventListener('zulors:account-scope-changed', (event) => {
        const currentStore = timelineScopeStore;

        if(! currentStore) {
            return;
        }

        const scope = event.detail?.viewerId ? `user:${event.detail.viewerId}` : 'guest';
        if(scope === activeTimelineViewerScope) return;
        activeTimelineViewerScope = scope;
        currentStore.abortFeedRequest();
        currentStore.refreshRequestId++;
        currentStore.viewerScopeGeneration++;
        currentStore.warmPromise = null;
        currentStore.cacheHydrationPromise = null;
        currentStore.posts = [];
        currentStore.update = [];
        currentStore.pendingSnapshot = null;
        currentStore.isRefreshingFirstPage = false;
        currentStore.feedType = 'for_you';
        currentStore.feedMeta = { ...defaultFeedMeta };
        currentStore.feedEtag = null;
        currentStore.feedSnapshotHash = null;
        currentStore.feedCacheHydratedAt = 0;
        currentStore.lastFirstPageLoadedAt = 0;
        currentStore.lastPreparedOpenAt = 0;
        currentStore.filter.page = 1;
        currentStore.feedSessionId = createFeedSessionId();
        currentStore.refreshReason = 'initial';

        if(Object.prototype.hasOwnProperty.call(currentStore.filter, 'onset')) {
            currentStore.filter.onset = null;
        }

        if(window.__zulorsBoot?.cachedBootstrap) {
            window.__zulorsBoot.cachedBootstrap.home_feed = null;
        }

        const cachedSnapshot = readFeedSnapshotSync(getFeedViewerKey(), getTimelineCacheKey(), []);

        if(cachedSnapshot.posts.length) {
            currentStore.applyCachedFeedSnapshot(cachedSnapshot);
        }

        if(scope !== 'guest') currentStore.warmFirstPage().catch(() => {});
    });
};

const isAuthenticatedBoot = function() {
    if(typeof window === 'undefined') {
        return Boolean(getBootAuthUserId());
    }

    if(Object.prototype.hasOwnProperty.call(window.__zulorsBoot || {}, 'isAuthenticated')) {
        return Boolean(window.__zulorsBoot.isAuthenticated);
    }

    return Boolean(window.__zulorsBoot?.isAuthenticated || getBootAuthUserId());
};

const wait = function(timeout) {
    return new Promise((resolve) => {
        setTimeout(resolve, timeout);
    });
};

const isFeedCancellationError = (error) => {
    return error?.name === 'AbortError'
        || error?.name === 'CanceledError'
        || error?.code === 'ERR_CANCELED'
        || error?.__CANCEL__ === true;
};

const isRetryableFeedError = (error) => {
    if(isFeedCancellationError(error)) return false;

    const status = Number(error?.response?.status || 0);
    if(!status) return true;

    return status === 408 || status === 425 || status === 429 || status >= 500;
};

const getFeedRetryDelay = (error, attempt) => {
    const headers = error?.response?.headers;
    const retryAfter = typeof headers?.get === 'function'
        ? headers.get('retry-after')
        : (headers?.['retry-after'] ?? headers?.['Retry-After']);

    if(retryAfter !== undefined && retryAfter !== null && retryAfter !== '') {
        const seconds = Number(retryAfter);
        const retryAt = Number.isFinite(seconds)
            ? seconds * 1000
            : Math.max(0, Date.parse(retryAfter) - Date.now());

        return Number.isFinite(retryAt) && retryAt <= 5000 ? retryAt : null;
    }

    const baseDelay = attempt === 1 ? 250 : 750;

    return Math.round(baseDelay * (0.8 + Math.random() * 0.4));
};

const bootHomeFeed = function() {
    if(typeof window === 'undefined') {
        return null;
    }

    const payload = window.__zulorsBoot?.cachedBootstrap?.home_feed ?? null;

    return Array.isArray(payload?.posts) && payload.posts.length ? payload : null;
};

const bootSharedFeed = function() {
    if(typeof window === 'undefined' || isAuthenticatedBoot()) {
        return null;
    }

    const payload = window.__zulorsBoot?.sharedFeed ?? null;

    return Array.isArray(payload?.posts) && payload.posts.length ? payload : null;
};

const waitForBootSharedFeed = async function(timeout = 160) {
    const seedFeed = bootSharedFeed();

    if(seedFeed) {
        return seedFeed;
    }

    if(typeof window === 'undefined' || ! window.__zulorsBoot?.sharedFeedRequest) {
        return null;
    }

    try {
        const response = await Promise.race([
            window.__zulorsBoot.sharedFeedRequest,
            wait(timeout).then(() => null)
        ]);

        return response?.data?.data ?? bootSharedFeed();
    }
    catch (error) {
        return bootSharedFeed();
    }
};

const useTimelineStore = defineStore('mobile_timeline_store', {
    // This is used to tell the postDeleteListener to listen to this store
    // This is used only for timeline stores, on desktop and mobile with the same logic.
    
    deleteAware: true,
    state: function() {
        const sharedCachedSnapshot = isAuthenticatedBoot()
            ? { data: bootHomeFeed()?.posts ?? [], isFresh: true, isStale: false }
            : readLocalFirstSnapshot(getPublicFeedCacheKey(), bootSharedFeed()?.posts ?? [], sharedFeedCacheTtl, sharedFeedCacheMaxAge);
        const cachedSnapshot = readFeedSnapshotSync(getFeedViewerKey(), getTimelineCacheKey(), sharedCachedSnapshot.data);
        const cachedPosts = cachedSnapshot.posts;

        warmHomeFeedMedia(cachedPosts);

		return {
			posts: cachedPosts,
            update: [],
            warmPromise: null,
            firstPagePromise: null,
            cacheHydrationPromise: null,
            feedType: 'for_you',
            feedMeta: extractFeedMeta(cachedSnapshot.meta),
            feedEtag: cachedSnapshot.etag,
            feedSnapshotHash: cachedSnapshot.snapshotHash,
            feedCacheHydratedAt: cachedSnapshot.timestamp,
            feedSessionId: extractFeedMeta(cachedSnapshot.meta).sessionId || createFeedSessionId(),
            viewerScopeGeneration: 0,
            refreshReason: 'initial',
            isRefreshingFirstPage: false,
            refreshRequestId: 0,
            requestController: null,
            pendingSnapshot: null,
            lastFirstPageLoadedAt: 0,
            lastVisibleRefreshAt: 0,
            lastPreparedOpenAt: 0,
			filter: {
				page: 1
			}
		}
	},
    actions: {
        updateFeed: async function() {
            installTimelineScopeEvents(this);
            const viewerScopeGeneration = this.viewerScopeGeneration;
            const latestServerPost = this.posts.find((postData) => {
                return ! isOptimisticPost(postData);
            });

            if(! latestServerPost) {
                if(this.firstPagePromise) {
                    await this.firstPagePromise;
                }
                else if(homeFeedStartupEnabled()) {
                    await this.warmFirstPage();
                }
                else {
                    await this.refreshFirstPage();
                }

                return false;
            }

            try {
                const response = await colibriAPI().userTimeline().params({
					filter: {
						onset: latestServerPost.id,
						type: this.feedType,
						session_id: this.feedSessionId,
						refresh_reason: 'update'
					}
				}).getFrom('feed');

                if(viewerScopeGeneration !== this.viewerScopeGeneration) return false;
                this.update = filterSeenFeedPosts(getFeedViewerKey(), response.data.data);
                return true;
            }
            catch(error) {
                if(viewerScopeGeneration === this.viewerScopeGeneration) this.update = [];
                throw error;
            }
        },
        applyUpdate: function({ preserveExistingPosts = false } = {}) {
            if(this.pendingSnapshot) {
                const snapshot = this.pendingSnapshot;
                this.pendingSnapshot = null;
                this.feedSessionId = snapshot.sessionId;
                this.refreshReason = 'open';
                this.filter.page = 1;
                const snapshotPostIds = new Set(snapshot.posts.map((postData) => postData.id));
                const incrementalPosts = [];
                this.update.forEach((postData) => {
                    if(!snapshotPostIds.has(postData.id)) {
                        snapshotPostIds.add(postData.id);
                        incrementalPosts.push(postData);
                    }
                });
                const snapshotPosts = incrementalPosts.concat(filterSeenFeedPosts(getFeedViewerKey(), snapshot.posts));
                if(preserveExistingPosts) {
                    snapshotPosts.push(...this.posts.filter((postData) => !snapshotPostIds.has(postData.id)));
                }
                this.posts = this.mergeOptimisticPosts(snapshotPosts);
                this.applyFeedMeta(snapshot.meta);
                this.feedEtag = snapshot.etag;
                this.feedSnapshotHash = snapshot.snapshotHash;
                this.update = [];
                this.persistFirstPage();
                return;
            }

            // Check if post already exists before adding
            // Otherwise, add the post to the beginning of the posts array.

            const existingIds = new Set(this.posts.map((post) => post.id));

            const incoming = this.update.filter(post => !existingIds.has(post.id));
            prefetchTimelineMedia(incoming);
            this.posts = incoming.concat(this.posts);

            this.update = [];
            this.persistFirstPage();
        },
        previewRefreshImmediately: function() {
            const firstPostId = this.posts[0]?.id;

            if(this.pendingSnapshot || this.update.length) {
                this.applyUpdate();

                if(this.posts[0]?.id !== firstPostId) {
                    return true;
                }
            }

            return false;
        },
        initialLoad: async function() {
            installTimelineScopeEvents(this);

            if(this.posts.length) {
                return;
            }

            if(isAuthenticatedBoot()) {
                // Read the viewer's cache and request the first page in parallel.
                await this.warmFirstPage();
                return;
            }

            await this.hydrateCachedFirstPage({ timeoutMs: 120 });
            if(this.posts.length) return;

            const seedFeed = await waitForBootSharedFeed(120);
            if(this.posts.length || this.hydrateBootFeed(seedFeed)) return;

            await this.warmFirstPage();
        },
        retryInitialLoad: function() {
            this.abortFeedRequest();
            this.refreshRequestId++;
            this.isRefreshingFirstPage = false;
            this.warmPromise = null;

            return this.warmFirstPage();
        },
        refreshFirstPage: function(options = {}) {
            const replace = options.supersede !== false;
            const { supersede, ...requestOptions } = options;

            return coalesceFirstPageRequest(this, () => {
                const requestId = ++this.refreshRequestId;
                const refreshReason = requestOptions.refreshReason || 'refresh';
                const requestController = typeof AbortController !== 'undefined' ? new AbortController() : null;
                this.requestController = requestController;
                const initialPrefetch = refreshReason === 'warm' && !this.posts.length && this.feedType === 'for_you'
                    ? takeStartupFeedPrefetch(getBootAuthUserId(), requestController?.signal)
                    : null;
                const sessionId = initialPrefetch?.sessionId ?? (requestOptions.revalidate ? this.feedSessionId : createFeedSessionId());

                return this.fetchFirstPageWithRetry(requestOptions.attempts || 1, {
                    ...requestOptions,
                    requestId,
                    sessionId,
                    refreshReason,
                    initialPrefetch,
                    signal: requestController?.signal
                });
            }, {
                replace: replace,
                abortPrevious: () => this.abortFeedRequest()
            });
        },
        warmFirstPage: function() {
            installTimelineScopeEvents(this);

            if(this.posts.length) {
                warmHomeFeedMedia(this.posts);

                const cachedAt = this.lastFirstPageLoadedAt || this.feedCacheHydratedAt;
                if(! this.warmPromise && cachedAt && Date.now() - cachedAt > feedSnapshotStaleAfterMs) {
                    const warmPromise = this.refreshFirstPage({ refreshReason: 'warm', attempts: 1, supersede: false, revalidate: Boolean(this.feedEtag) })
                        .catch(() => this.posts)
                        .finally(() => {
                            if(this.warmPromise === warmPromise) {
                                this.warmPromise = null;
                            }
                        });
                    this.warmPromise = warmPromise;
                }

                return Promise.resolve(this.posts);
            }

            this.hydrateCachedFirstPage({
                timeoutMs: 80
            }).catch(() => {});

            const seedFeed = bootSharedFeed();

            if(seedFeed?.posts?.length && this.hydrateBootFeed(seedFeed)) {
                return Promise.resolve(this.posts);
            }

            if(this.warmPromise) {
                return this.warmPromise;
            }

            const warmPromise = this.refreshFirstPage({ refreshReason: 'warm', attempts: 3, supersede: false })
                .then(response => response?.data?.data ?? this.posts)
                .finally(() => {
                    if(this.warmPromise === warmPromise) {
                        this.warmPromise = null;
                    }
                });
            this.warmPromise = warmPromise;

            return this.warmPromise;
        },
        fetchFirstPageWithRetry: async function(attempts = 1, options = {}) {
            const requestAttempts = Math.min(3, Math.max(1, attempts));
            let lastError = null;
            const startedAt = performance.now();

            for(let attempt = 1; attempt <= requestAttempts; attempt++) {
                try {
                    return await this.fetchFirstPage(attempt === 1 ? options : { ...options, initialPrefetch: null });
                } catch (error) {
                    lastError = error;

                    if(options.signal?.aborted || isFeedCancellationError(error)) {
                        if(['initial', 'warm', 'retry'].includes(options.refreshReason)) {
                            queueMetric('home_feed_initial_abort', performance.now() - startedAt, { category: 'timeline' });
                        }
                        throw error;
                    }

                    if(attempt < requestAttempts && isRetryableFeedError(error)) {
                        const delay = getFeedRetryDelay(error, attempt);

                        if(delay !== null) {
                            await wait(delay);
                            continue;
                        }
                    }

                    break;
                }
            }

            if(['initial', 'warm', 'retry'].includes(options.refreshReason)) {
                queueMetric('home_feed_initial_failure', performance.now() - startedAt, { category: 'timeline' });
            }

            if(! this.posts.length) {
                this.posts = [];
            }

            throw lastError;
        },
        fetchFirstPage: async function(options = {}) {
            installTimelineScopeEvents(this);
            this.isRefreshingFirstPage = true;
            const startedAt = performance.now();
            const requestId = options.requestId ?? ++this.refreshRequestId;
            const sessionId = options.sessionId || createFeedSessionId();
            const refreshReason = options.refreshReason || 'refresh';
            const request = colibriAPI().userTimeline().params({
                filter: {
                    page: 1,
                    type: this.feedType,
                    session_id: sessionId,
                    refresh_reason: refreshReason,
                    fast_start: ['initial', 'open', 'warm', 'return', 'home_tap', 'pull'].includes(refreshReason)
                }
            });
            const validatorHeaders = sessionId === this.feedSessionId
                ? buildFeedValidatorHeaders(this.feedEtag)
                : {};

            if(Object.keys(validatorHeaders).length) {
                request.withHeaders(validatorHeaders);
            }

            if(options.signal) request.withSignal(options.signal);

            return await fetchStartupFeedPage(request, options).then((response) => {
                if(requestId !== this.refreshRequestId) {
                    return response;
                }

                if(['initial', 'warm'].includes(refreshReason)) {
                    queueMetric('home_feed_ready', performance.now() - startedAt, { category: 'timeline' });
                }

                if(isNotModifiedResponse(response)) {
                    this.lastFirstPageLoadedAt = Date.now();
                    this.persistFirstPage({
                        etag: this.feedEtag,
                        snapshotHash: this.feedSnapshotHash,
                        meta: this.feedMeta
                    });

                    return response;
                }

                const posts = filterSeenFeedPosts(getFeedViewerKey(), response.data.data);

                warmHomeFeedMedia(posts);

                if(this.posts.length) {
                    this.lastFirstPageLoadedAt = Date.now();
                    this.pendingSnapshot = {
                        posts,
                        sessionId,
                        meta: response?.data?.meta,
                        etag: responseEtag(response),
                        snapshotHash: responseSnapshotHash(response)
                    };
                    this.update = posts.filter((postData) => ! this.posts.some((current) => current.id === postData.id));
                    return response;
                }

                this.filter.page = 1;
                this.feedSessionId = sessionId;
                this.refreshReason = refreshReason;
                this.pendingSnapshot = null;
                this.posts = this.mergeOptimisticPosts(posts);
                this.applyFeedMeta(response?.data?.meta);
                this.feedEtag = responseEtag(response) || this.feedEtag;
                this.feedSnapshotHash = responseSnapshotHash(response) || this.feedSnapshotHash;
                this.lastFirstPageLoadedAt = Date.now();
                this.persistFirstPage({
                    etag: this.feedEtag,
                    snapshotHash: this.feedSnapshotHash,
                    meta: response?.data?.meta ?? this.feedMeta
                });

                return response;
            }).catch((error) => {
                if(requestId === this.refreshRequestId && isAuthCachePurgeError(error)) {
                    evictViewerFeedSnapshots(getFeedViewerKey()).catch(() => {});
                    window.ZulorsStartup?.clearHomePreview?.();
                }

                throw error;
            }).finally(() => {
                if(requestId === this.refreshRequestId) {
                    this.isRefreshingFirstPage = false;
                }

                if(options.signal && this.requestController?.signal === options.signal) {
                    this.requestController = null;
                }
            });
        },
        hydrateBootFeed: function(homeFeed) {
            installTimelineScopeEvents(this);
            const posts = filterSeenFeedPosts(getFeedViewerKey(), Array.isArray(homeFeed?.posts) ? homeFeed.posts : []);

            if(! posts.length) {
                return false;
            }

            warmHomeFeedMedia(posts);

            this.feedType = homeFeed?.type || this.feedType;
            this.applyFeedMeta(homeFeed?.meta || homeFeed);
            this.feedSessionId = homeFeed?.session_id || this.feedSessionId;
            this.refreshReason = homeFeed?.refresh_reason || this.refreshReason;
            this.filter.page = 1;
            this.posts = this.mergeOptimisticPosts(posts);
            this.persistFirstPage();

            return true;
        },
        hydrateCachedFirstPage: async function(options = {}) {
            if(this.posts.length) {
                return true;
            }

            if(this.cacheHydrationPromise) {
                return this.cacheHydrationPromise;
            }

            const timeoutMs = Math.max(0, Number(options.timeoutMs || 120));
            const readPromise = readFeedSnapshot(getFeedViewerKey(), getTimelineCacheKey(), []);

            const viewerScopeGeneration = this.viewerScopeGeneration;
            const cacheHydrationPromise = Promise.race([
                readPromise,
                wait(timeoutMs).then(() => null)
            ]).then((snapshot) => {
                if(viewerScopeGeneration !== this.viewerScopeGeneration) {
                    return false;
                }

                if(!this.posts.length && snapshot?.posts?.length) {
                    return this.applyCachedFeedSnapshot(snapshot);
                }

                readPromise.then((lateSnapshot) => {
                    if(viewerScopeGeneration === this.viewerScopeGeneration && ! this.posts.length && lateSnapshot?.posts?.length) {
                        this.applyCachedFeedSnapshot(lateSnapshot);
                    }
                }).catch(() => {});

                return false;
            }).finally(() => {
                if(this.cacheHydrationPromise === cacheHydrationPromise) {
                    this.cacheHydrationPromise = null;
                }
            });
            this.cacheHydrationPromise = cacheHydrationPromise;

            return cacheHydrationPromise;
        },
        applyCachedFeedSnapshot: function(snapshot) {
            const posts = filterSeenFeedPosts(getFeedViewerKey(), Array.isArray(snapshot?.posts) ? snapshot.posts : []);

            if(! posts.length) {
                return false;
            }

            warmHomeFeedMedia(posts);

            this.posts = this.mergeOptimisticPosts(posts);
            this.feedEtag = snapshot.etag || this.feedEtag;
            this.feedSnapshotHash = snapshot.snapshotHash || this.feedSnapshotHash;
            this.feedCacheHydratedAt = snapshot.timestamp || this.feedCacheHydratedAt;
            this.applyFeedMeta(snapshot.meta);

            return true;
        },
        loadNextPage: async function() {
            installTimelineScopeEvents(this);
            this.abortFeedRequest();
            const requestController = typeof AbortController !== 'undefined' ? new AbortController() : null;
            this.requestController = requestController;
            const previousPage = this.filter.page;
            const viewerScopeGeneration = this.viewerScopeGeneration;
            const sessionId = this.feedSessionId;
            this.filter.page = previousPage + 1;

            try {
                const response = await this.load({ signal: requestController?.signal });
                if(this.feedType === 'for_you' && Array.isArray(response?.data?.data)) {
                    response.data.data = filterSeenFeedPosts(getFeedViewerKey(), response.data.data);
                }
                if(sessionId === this.feedSessionId) {
                    this.applyFeedMeta(response?.data?.meta, false);
                }
                return response;
            } catch (error) {
                if(viewerScopeGeneration === this.viewerScopeGeneration
                    && sessionId === this.feedSessionId && [409, 422].includes(error?.response?.status)) {
                    const nextSessionId = createFeedSessionId();
                    const response = await colibriAPI().userTimeline().with({ filter: {
                        type: this.feedType, page: 1, session_id: nextSessionId,
                        refresh_reason: 'resume',
                        resume_post_ids: this.posts.filter(post => post.type !== 'ad')
                            .slice(-200).map(post => Number(post.id)).filter(Number.isFinite),
                    } }).withSignal(requestController?.signal).sendTo('feed/resume').catch(resumeError => {
                        if(viewerScopeGeneration === this.viewerScopeGeneration && sessionId === this.feedSessionId) this.filter.page = previousPage;
                        throw resumeError;
                    });
                    if(viewerScopeGeneration !== this.viewerScopeGeneration || sessionId !== this.feedSessionId) {
                        throw new DOMException('Feed changed during resume', 'AbortError');
                    }
                    if(this.feedType === 'for_you' && Array.isArray(response?.data?.data)) {
                        response.data.data = filterSeenFeedPosts(getFeedViewerKey(), response.data.data);
                    }
                    this.feedSessionId = nextSessionId;
                    this.filter.page = 1;
                    this.applyFeedMeta(response?.data?.meta);
                    return response;
                }
                if(viewerScopeGeneration === this.viewerScopeGeneration) {
                    this.filter.page = previousPage;
                }
                throw error;
            } finally {
                if(this.requestController === requestController) this.requestController = null;
            }
        },
        load: async function(options = {}) {
            return await colibriAPI().userTimeline().params({
                filter: this.requestFilter()
            }).withSignal(options.signal).getFrom('feed');
        },
        abortFeedRequest: function() {
            this.requestController?.abort?.();
            this.requestController = null;
            this.firstPagePromise = null;
        },
        appendPosts: function(posts) {
            const existingIds = new Set(this.posts.map((postData) => postData.id));
            const nextPosts = filterSeenFeedPosts(getFeedViewerKey(), posts)
                .filter((postData) => ! existingIds.has(postData.id));

            prefetchTimelineMedia(nextPosts);
            this.posts = this.posts.concat(nextPosts);
            this.persistFirstPage();

            return nextPosts.length > 0;
        },
        prependPost: function(postData) {
            if(this.feedType === 'for_you' && filterSeenFeedPosts(getFeedViewerKey(), [postData]).length === 0) {
                return this.posts;
            }
            this.posts = this.posts.filter((item) => {
                return item.id != postData.id;
            });

            prefetchTimelineMedia([postData]);
            this.posts.unshift(postData);
            this.persistFirstPage();

            return this.posts;
        },
        prependOptimisticPost: function(postData) {
            this.posts = this.posts.filter((item) => {
                return item.id != postData.id && item.meta?.client_id !== postData.meta?.client_id;
            });

            this.posts.unshift(postData);

            return this.posts;
        },
        replaceOptimisticPost: function(clientId, postData) {
            const postIndex = this.posts.findIndex((item) => {
                return item.meta?.client_id === clientId;
            });

            this.posts = this.posts.filter((item, index) => {
                return index === postIndex || item.id != postData.id;
            });

            prefetchTimelineMedia([postData]);

            if(postIndex !== -1) {
                this.posts.splice(postIndex, 1, postData);
            }
            else {
                this.posts.unshift(postData);
            }

            this.persistFirstPage();
        },
        removeOptimisticPost: function(clientId) {
            this.posts = this.posts.filter((item) => {
                return item.meta?.client_id !== clientId;
            });
        },
        removePost: function(postId) {
            let postIndex = this.posts.findIndex((item) => {
                return item.id == postId;
            });

            if(postIndex !== -1) {
                this.posts.splice(postIndex, 1);
                this.persistFirstPage();
            }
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
        updatePoll: function(pollData) {
            const postItem = this.posts.find((item) => {
                return item.id == pollData.post_id;
            });

            if(postItem) {
                postItem.relations.poll = pollData;
                this.persistFirstPage();
            }
        },
        updateCommentCount: function(postId, count) {
            const postItem = this.posts.find((item) => {
                return item.id == postId;
            });

            if(postItem) {
                postItem.comments_count = count;
                this.persistFirstPage();
            }
        },
        setPostMedia: function(mediaData) {
            const postItem = this.posts.find((item) => {
                return item.id == mediaData.mediaable_id;
            });

            if(postItem?.relations?.media?.length) {
                const mediaIndex = postItem.relations.media.findIndex((item) => {
                    return item.id == mediaData.id;
                });

                if(mediaIndex !== -1) {
                    postItem.relations.media.splice(mediaIndex, 1, mediaData);
                    this.persistFirstPage();
                }
            }
        },
        mergeOptimisticPosts: function(posts) {
            const missingOptimisticPosts = this.posts.filter((optimisticPost) => {
                return isOptimisticPost(optimisticPost) && ! posts.some((postData) => {
                    return postData.id == optimisticPost.id || postData.hash_id === optimisticPost.hash_id;
                });
            });

            return missingOptimisticPosts.concat(posts);
        },
        persistFirstPage: function(options = {}) {
            const posts = this.posts.filter((postData) => {
                return ! isOptimisticPost(postData) && postData?.type !== 'ad';
            }).slice(0, timelineCacheLimit);
            const snapshot = {
                posts: posts,
                meta: options.meta ?? this.feedMeta,
                etag: options.etag ?? this.feedEtag,
                snapshot_hash: options.snapshotHash ?? this.feedSnapshotHash,
            };

            this.feedEtag = snapshot.etag || this.feedEtag;
            this.feedSnapshotHash = snapshot.snapshot_hash || this.feedSnapshotHash;
            this.feedCacheHydratedAt = Date.now();

            writeFeedSnapshot(getFeedViewerKey(), getTimelineCacheKey(), snapshot).catch(() => {});
            saveShellSnapshot({ posts });

            if(! isAuthenticatedBoot()) {
                writeFeedSnapshot('guest', getPublicFeedCacheKey(), snapshot).catch(() => {});
            }
        },
        prefetchOpenFeed: async function(options = {}) {
            const minIntervalMs = Number(options.minIntervalMs || 12000);
            const now = Date.now();

            if(this.isRefreshingFirstPage || this.firstPagePromise || this.warmPromise) {
                return this.posts;
            }

            if((now - this.lastPreparedOpenAt) < minIntervalMs) {
                return this.posts;
            }

            this.lastPreparedOpenAt = now;

            const sessionId = createFeedSessionId();
            const currentSessionId = this.feedSessionId;

            try {
                const request = colibriAPI().userTimeline().params({
                    filter: {
                        page: 1,
                        type: this.feedType,
                        session_id: sessionId,
                        refresh_reason: options.refreshReason || 'open',
                        fast_start: false
                    }
                });
                const validatorHeaders = sessionId === this.feedSessionId ? buildFeedValidatorHeaders(this.feedEtag) : {};

                if(Object.keys(validatorHeaders).length) {
                    request.withHeaders(validatorHeaders);
                }

                const response = await request.getFrom('feed');

                if(isNotModifiedResponse(response)) {
                    this.persistFirstPage({
                        etag: this.feedEtag,
                        snapshotHash: this.feedSnapshotHash,
                        meta: this.feedMeta
                    });

                    return this.posts;
                }

                const posts = Array.isArray(response?.data?.data) ? response.data.data : [];

                if(! posts.length || currentSessionId !== this.feedSessionId) {
                    return this.posts;
                }

                warmHomeFeedMedia(posts);

                const incomingOrganic = posts.filter(post => post.type !== 'ad');
                const currentOrganic = this.posts.filter(post => post.type !== 'ad' && !post.meta?.is_optimistic)
                    .slice(0, incomingOrganic.length);
                if(incomingOrganic.length === currentOrganic.length
                    && incomingOrganic.every((post, index) => post.id === currentOrganic[index].id)) {
                    const freshById = new Map(incomingOrganic.map(post => [post.id, post]));
                    this.posts = this.posts.map(post => freshById.get(post.id) || post);
                    this.persistFirstPage();
                    return this.posts;
                }

                const cachedPosts = posts.filter((postData) => {
                    return ! isOptimisticPost(postData);
                }).slice(0, timelineCacheLimit);

                this.pendingSnapshot = {
                    posts: cachedPosts,
                    sessionId,
                    meta: response?.data?.meta,
                    etag: responseEtag(response),
                    snapshotHash: responseSnapshotHash(response)
                };
                const currentPostIds = new Set(this.posts.map((postData) => postData.id));
                const snapshotUpdates = cachedPosts.filter((postData) => !currentPostIds.has(postData.id));
                const snapshotUpdateIds = new Set(snapshotUpdates.map((postData) => postData.id));
                const incrementalUpdates = this.update.filter((postData) => !currentPostIds.has(postData.id)
                    && !snapshotUpdateIds.has(postData.id));
                this.update = incrementalUpdates.concat(snapshotUpdates);

                return cachedPosts;
            }
            catch (error) {
                return this.posts;
            }
        },
        refreshOnAppVisible: async function(options = {}) {
            const minIntervalMs = Number(options.minIntervalMs ?? 4000);
            const now = Date.now();

            const inFlightRequest = this.firstPagePromise || this.warmPromise;
            if(inFlightRequest) {
                try {
                    await inFlightRequest;
                }
                catch {}

                return this.posts;
            }

            if(this.isRefreshingFirstPage) {
                return this.posts;
            }

            if((now - this.lastVisibleRefreshAt) < minIntervalMs) {
                return this.posts;
            }

            this.lastVisibleRefreshAt = now;

            if(! this.posts.length) {
                return this.initialLoad();
            }

            return this.refreshFirstPage({
                refreshReason: options.refreshReason || 'open',
                attempts: options.attempts ?? 2
            }).then(() => this.posts);
        },
        startFeedSession: function(refreshReason = 'refresh') {
            ++this.refreshRequestId;
            this.feedSessionId = createFeedSessionId();
            this.refreshReason = refreshReason;
            this.pendingSnapshot = null;
        },
        applyFeedMeta: function(meta, replaceSessionId = true) {
            this.feedMeta = extractFeedMeta(meta, this.feedMeta);

            if(replaceSessionId && this.feedMeta.sessionId) {
                this.feedSessionId = this.feedMeta.sessionId;
            }

            return this.feedMeta;
        },
        shouldUseFastStart: function() {
            return ['initial', 'warm'].includes(this.refreshReason);
        },
        requestFilter: function() {
            return {
                ...this.filter,
                type: this.feedType,
                session_id: this.feedSessionId,
                refresh_reason: this.refreshReason,
                ...(this.filter.page > 1 && this.feedMeta.nextCursor ? { cursor: this.feedMeta.nextCursor } : {})
            };
        }
    }
});

export { useTimelineStore };
