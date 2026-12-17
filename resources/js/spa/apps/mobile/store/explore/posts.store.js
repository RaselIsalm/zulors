import { defineStore } from 'pinia';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
import { readCache, writeCache } from '@/kernel/services/cache/index.js';
import { prefetchTimelineMedia } from '@/kernel/services/media-prefetch/index.js';
import { useAuthStore } from '@M/store/auth/auth.store.js';

const normalizeQuery = function(query = '') {
	return String(query || '').trim().toLowerCase().slice(0, 80);
};

const getExplorePostsCacheKey = function(query = '') {
	const authStore = useAuthStore();

	return `colibri.mobile.explore.posts.first_page.v2.${authStore.userData?.id || 'guest'}.${normalizeQuery(query) || 'default'}`;
};

const explorePostsCacheLimit = 30;
const explorePostsCacheTtl = 1000 * 60 * 60 * 24;

const createFeedSessionId = function() {
	return `explore-posts-${Date.now()}-${Math.random().toString(36).slice(2)}`;
};

const useExplorePostsStore = defineStore('mobile_explore_posts_store', {
	deleteAware: true,
    state: function() {
		const cachedPosts = readCache(getExplorePostsCacheKey(), [], explorePostsCacheTtl);

		prefetchTimelineMedia(cachedPosts);

		return {
			updateAttempts: 0,
			posts: cachedPosts,
			update: [],
			warmPromise: null,
			searchRequest: null,
			refreshRequestId: 0,
			pendingSnapshot: null,
			nextCursor: null,
			feedType: 'for_you',
			feedSessionId: createFeedSessionId(),
			refreshReason: 'initial',
			filter: {
				page: 1,
				query: ''
			}
		}
	},
	actions: {
		updateFeed: async function() {
			if(! this.posts.length) {
				await this.refreshFirstPage();

				return this.posts.length > 0;
			}

            await colibriAPI().explore().params({
                filter: {
                    onset: this.posts.at(0).id,
					query: this.filter.query,
					type: this.feedType,
					session_id: this.feedSessionId,
					refresh_reason: 'update'
                }
            }).sendTo('posts').then((response) => {
                this.update = response.data.data;
            }).catch((error) => {
                if(error.response) {
                    this.update = [];
                }
            });
        },
		applyUpdate: function() {
			if(this.pendingSnapshot) {
				const snapshot = this.pendingSnapshot;
				this.pendingSnapshot = null;
				this.feedSessionId = snapshot.sessionId;
				this.refreshReason = snapshot.refreshReason;
				this.filter.page = 1;
				this.posts = snapshot.posts;
				this.nextCursor = snapshot.nextCursor;
				this.update = [];
				this.persistFirstPage();
				return;
			}

			const existingIds = new Set(this.posts.map((post) => post.id));

            this.update.forEach((postItem) => {
                const exists = existingIds.has(postItem.id);

                if (! exists) {
					prefetchTimelineMedia([postItem]);
                    this.posts.unshift(postItem);
					existingIds.add(postItem.id);
                }
            });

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

			if(this.posts.length < 2) {
				return false;
			}

			this.posts = [...this.posts.slice(1), this.posts[0]];

			return true;
		},
		makeLoadRequest: async function (filter = this.filter, sessionId = this.feedSessionId, refreshReason = this.refreshReason, signal) {
			return await colibriAPI().explore().with({
				filter: this.requestFilter(filter, sessionId, refreshReason)
			}).withSignal(signal).sendTo('posts');
		},
		cancelSearchRequest: function() {
			this.searchRequest?.abort();
			this.searchRequest = null;
		},
		fetchPosts: async function() {
			this.cancelSearchRequest();
			const request = new AbortController();
			this.searchRequest = request;
			const filter = { ...this.filter };
			const sessionId = this.feedSessionId;
			const cacheKey = getExplorePostsCacheKey(filter.query);

			try {
				const response = await this.makeLoadRequest(filter, sessionId, this.refreshReason, request.signal);
				if (request.signal.aborted || sessionId !== this.feedSessionId
					|| cacheKey !== getExplorePostsCacheKey(this.filter.query)) return;

				this.posts = response.data.data;
				this.nextCursor = response?.data?.meta?.feed?.next_cursor ?? null;
				prefetchTimelineMedia(this.posts);
				this.persistFirstPage();
			}
			catch (error) {
				if (!request.signal.aborted) throw error;
			}
			finally {
				if (this.searchRequest === request) this.searchRequest = null;
			}
		},
		refreshFirstPage: async function(options = {}) {
			const requestId = ++this.refreshRequestId;
			const sessionId = createFeedSessionId();
			const refreshReason = options.refreshReason || 'refresh';
			const response = await this.makeLoadRequest({ ...this.filter, page: 1 }, sessionId, refreshReason);
			if(requestId !== this.refreshRequestId) return response;
			const posts = response?.data?.data || [];
			prefetchTimelineMedia(posts);
			if(this.posts.length) {
				this.pendingSnapshot = { posts, sessionId, refreshReason, nextCursor: response?.data?.meta?.feed?.next_cursor ?? null };
				this.update = posts.filter((postData) => ! this.posts.some((current) => current.id === postData.id));
			}
			else {
				this.posts = posts;
				this.feedSessionId = sessionId;
				this.refreshReason = refreshReason;
				this.nextCursor = response?.data?.meta?.feed?.next_cursor ?? null;
				this.filter.page = 1;
				this.persistFirstPage();
			}
			return response;
		},
		loadMorePosts: async function() {
			const sessionId = this.feedSessionId;
			return await this.makeLoadRequest().then((response) => {
				if(sessionId !== this.feedSessionId) return false;
				let posts = response.data.data;
				this.nextCursor = response?.data?.meta?.feed?.next_cursor ?? null;
				const existingIds = new Set(this.posts.map((postData) => postData.id));
				const nextPosts = posts.filter((postData) => ! existingIds.has(postData.id));
				
				if (nextPosts.length) {
					this.posts = this.posts.concat(nextPosts);
					prefetchTimelineMedia(nextPosts);
					this.persistFirstPage();
					return true;
				}

				return false;
			}).catch(() => {
				return false;
			});
		},
		getLastPostId: function() {
			return this.posts.at(-1).id;
		},
		resetFilter: function() {
			this.filter = {
				page: 1,
				query: ''
			};
			this.startFeedSession('open');

			if(! this.hydrateCachedFirstPage()) {
				this.posts = [];
			}
		},
		hydrateCachedFirstPage: function(query = this.filter.query) {
			const cachedPosts = readCache(getExplorePostsCacheKey(query), [], explorePostsCacheTtl);

			if(cachedPosts.length) {
				this.posts = cachedPosts;
				prefetchTimelineMedia(cachedPosts);

				return true;
			}

			return false;
		},
		warmFirstPage: async function() {
			if(this.posts.length) {
				prefetchTimelineMedia(this.posts);
			}

			if(this.warmPromise) {
				return this.warmPromise;
			}

			this.startFeedSession('warm');

			this.warmPromise = this.makeLoadRequest({
				page: 1,
				query: ''
			}).then((response) => {
				const posts = response.data.data;

				prefetchTimelineMedia(posts);
				writeCache(getExplorePostsCacheKey(), posts.slice(0, explorePostsCacheLimit));

				if(! this.filter.query && this.filter.page === 1 && ! this.posts.length) {
					this.posts = posts;
					this.nextCursor = response?.data?.meta?.feed?.next_cursor ?? null;
				}

				return posts;
			}).finally(() => {
				this.warmPromise = null;
			});

			return this.warmPromise;
		},
		persistFirstPage: function() {
			if(this.filter.page !== 1) {
				return;
			}

			writeCache(getExplorePostsCacheKey(this.filter.query), this.posts.slice(0, explorePostsCacheLimit));
		},
		startFeedSession: function(refreshReason = 'refresh') {
			this.cancelSearchRequest();
			++this.refreshRequestId;
			this.feedSessionId = createFeedSessionId();
			this.refreshReason = refreshReason;
			this.pendingSnapshot = null;
			this.nextCursor = null;
		},
		requestFilter: function(filter = this.filter, sessionId = this.feedSessionId, refreshReason = this.refreshReason) {
			return {
				...filter,
				type: this.feedType,
				session_id: sessionId,
				refresh_reason: refreshReason,
				...(filter.page > 1 && ! filter.query && this.nextCursor ? { cursor: this.nextCursor } : {})
			};
		}
    }
});

export { useExplorePostsStore };
