import { defineStore } from 'pinia';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
import { readCache, writeCache } from '@/kernel/services/cache/index.js';
import { useAuthStore } from '@D/store/auth/auth.store.js';
import { queueMetric } from '@/kernel/services/performance/index.js';

const DEFAULT_STORY_REACTION_ID = '2764-fe0f';
const storyCacheTtl = 1000 * 60 * 60;
let storiesRailRequest = null;
let storiesRailLoadedAt = 0;
let storyViewerGeneration = 0;
let activeStoryViewerScope = null;
let storyScopeStore = null;
let storyScopeEventsInstalled = false;

const monotonicNow = () => globalThis.performance?.now?.() ?? Date.now();
const wait = (timeout) => new Promise(resolve => setTimeout(resolve, timeout));
const getStoryViewerId = () => useAuthStore().userData?.id ?? null;
const getStoryViewerScope = (viewerId) => String(viewerId || 'guest');

const requestStoryRailPart = async (request, isCurrentScope) => {
    const retryDelays = [0, 350, 900];

    for(const [attempt, delay] of retryDelays.entries()) {
        if(delay) await wait(delay);
        if(!isCurrentScope()) return;

        try {
            return await request();
        }
        catch(error) {
            const canRetry = isCurrentScope()
                && Boolean(window.__zulorsBoot?.serverAuthenticated)
                && (!error?.response || [401, 419, 500, 502, 503, 504].includes(error.response.status))
                && attempt < retryDelays.length - 1;

            if(!canRetry) throw error;
        }
    }
};

const getStoriesFeedCacheKey = function(viewerId = getStoryViewerId()) {
    return `colibri.desktop.stories.feed.v2.${viewerId || 'guest'}`;
};

const getStoriesRailCacheKey = function(viewerId = getStoryViewerId()) {
    return `colibri.desktop.stories.rail.v2.${viewerId || 'guest'}`;
};

const restoreStoryViewerCache = (store, viewerId) => {
    store.storiesFeed = readCache(getStoriesFeedCacheKey(viewerId), [], storyCacheTtl).filter(storyVisibleInFeed);
    store.storyRail = readCache(getStoriesRailCacheKey(viewerId), [], storyCacheTtl);
    store.stories = [];
    store.isLoadingSuggestions = false;
    store.storySuggestionsFailed = false;
    store.storyStoriesFailed = false;
    store.nextStoryRailOffset = null;
};

const installStoryScopeEvents = (store) => {
    storyScopeStore = store;

    if(storyScopeEventsInstalled || typeof window === 'undefined') {
        return;
    }

    storyScopeEventsInstalled = true;
    window.addEventListener('zulors:account-scope-changed', (event) => {
        const currentStore = storyScopeStore;
        const viewerId = event.detail?.viewerId ?? null;

        if(! currentStore) {
            return;
        }

        activeStoryViewerScope = getStoryViewerScope(viewerId);
        storyViewerGeneration++;
        storiesRailRequest = null;
        storiesRailLoadedAt = 0;
        restoreStoryViewerCache(currentStore, viewerId);

        if(viewerId) {
            currentStore.fetchStoriesRail().catch(() => {});
        }
    });
};

const ensureStoryViewerScope = (store) => {
    installStoryScopeEvents(store);

    const viewerId = getStoryViewerId();
    const scope = getStoryViewerScope(viewerId);

    if(activeStoryViewerScope !== scope) {
        activeStoryViewerScope = scope;
        storyViewerGeneration++;
        storiesRailRequest = null;
        storiesRailLoadedAt = 0;
        restoreStoryViewerCache(store, viewerId);
    }

    return { viewerId, scope, generation: storyViewerGeneration };
};

const storyVisibleInFeed = function(storyItem) {
    return ! (storyItem?.status === 'processing' && storyItem?.progress?.stage === 'failed');
};

const frameVisibleInStory = function(frameItem) {
    const isFailed = frameItem?.progress?.stage === 'failed' || frameItem?.media?.status === 'failed';

    return ! (frameItem?.status === 'processing' && isFailed);
};

const visibleStories = function(stories) {
	return (Array.isArray(stories) ? stories : []).filter(Boolean).map((storyItem) => {
        return {
            ...storyItem,
            relations: {
                ...storyItem.relations,
                frames: (Array.isArray(storyItem.relations?.frames) ? storyItem.relations.frames : []).filter(frameVisibleInStory)
            }
        };
    }).filter((storyItem) => {
        return storyItem.relations.frames.length > 0;
    });
};

const useStoriesStore = defineStore('stories_store', {
    state: function() {
		return {
			storiesFeed: readCache(getStoriesFeedCacheKey(), [], storyCacheTtl).filter(storyVisibleInFeed),
            storyRail: readCache(getStoriesRailCacheKey(), [], storyCacheTtl),
            stories: [],
            isLoadingSuggestions: false,
            storySuggestionsFailed: false,
            storyStoriesFailed: false,
            nextStoryRailOffset: null,
            isLoadingMoreStories: false
		}
	},
    getters: {
        hasProcessingStories: (state) => {
            return state.storiesFeed.some((storyItem) => {
                return storyItem.status === 'processing' && ! ['failed', 'ready'].includes(storyItem.progress?.stage);
            });
        }
    },
    actions: {
        applyStoryFrameReactionState: function(frameId, payload = {}) {
            this.stories.forEach((storyItem) => {
                const frameData = storyItem.relations.frames.find((frameItem) => {
                    return frameItem.id === frameId;
                });

                if(frameData) {
                    if(Object.prototype.hasOwnProperty.call(payload, 'likes_count')) {
                        frameData.likes_count = payload.likes_count;
                    }

                    if(Object.prototype.hasOwnProperty.call(payload, 'reactions_count')) {
                        frameData.reactions_count = payload.reactions_count;
                    }

                    if(Object.prototype.hasOwnProperty.call(payload, 'reactions_summary')) {
                        frameData.reactions_summary = payload.reactions_summary;
                    }

                    if(Object.prototype.hasOwnProperty.call(payload, 'activity')) {
                        frameData.activity = {
                            ...frameData.activity,
                            ...payload.activity
                        };
                    }
                }
            });
        },
        applyStoryFrameLikeState: function(frameId, payload = {}) {
            this.applyStoryFrameReactionState(frameId, payload);
        },
        prependFeedItem: function(storyData) {
            if(! storyData) {
                return;
            }

            if(! storyVisibleInFeed(storyData)) {
                this.removeFeedItem(storyData.story_uuid);

                return;
            }

            const storyIndex = this.storiesFeed.findIndex((storyItem) => {
                return storyItem.story_uuid === storyData.story_uuid;
            });

            if(storyIndex !== -1) {
                this.storiesFeed.splice(storyIndex, 1);
            }

            this.storiesFeed.unshift(storyData);
            writeCache(getStoriesFeedCacheKey(), this.storiesFeed);
            this.fetchStoriesRail().catch(() => {});
        },
        removeFeedItem: function(storyUUID) {
            this.storiesFeed = this.storiesFeed.filter((storyItem) => {
                return storyItem.story_uuid !== storyUUID;
            });

            writeCache(getStoriesFeedCacheKey(), this.storiesFeed);
            this.fetchStoriesRail().catch(() => {});
        },
        fetchStoriesFeed: async function() {
            const state = this;
            const { viewerId, scope, generation } = ensureStoryViewerScope(state);

            await colibriAPI().stories().getFrom('feed').then((response) => {
                if(generation !== storyViewerGeneration || scope !== getStoryViewerScope(getStoryViewerId())) {
                    return state.storiesFeed;
                }

                state.storiesFeed = response.data.data.filter(storyVisibleInFeed);
                writeCache(getStoriesFeedCacheKey(viewerId), state.storiesFeed);

                return state.storiesFeed;
            }).catch((error) => {
                if(generation !== storyViewerGeneration) {
                    return state.storiesFeed;
                }

                if(error.response) {
                    throw new Error(error.response.data.message);
                }
            });
        },
        fetchStoriesRail: function({ maxAgeMs = 0 } = {}) {
            const { viewerId, scope, generation } = ensureStoryViewerScope(this);

            if(storiesRailRequest?.scope === scope && storiesRailRequest?.generation === generation) {
                return storiesRailRequest.promise;
            }

            if(!viewerId || (maxAgeMs && Date.now() - storiesRailLoadedAt < maxAgeMs)) {
                return Promise.resolve(this.storyRail);
            }

            const startedAt = monotonicNow();
            const currentScope = () => generation === storyViewerGeneration && scope === getStoryViewerScope(getStoryViewerId());
            let stories = this.storyRail.filter(item => item.type === 'story');
            let suggestions = this.storyRail.filter(item => item.type === 'suggestion');

            if(!suggestions.length) {
                this.isLoadingSuggestions = true;
                this.storySuggestionsFailed = false;
            }

            const applyParts = () => {
                const owners = new Set(stories.map(item => item.user?.id));
                this.storyRail = [...stories, ...suggestions.filter(item => !owners.has(item.user?.id))];
                this.storiesFeed = stories;
                writeCache(getStoriesFeedCacheKey(viewerId), stories);
                writeCache(getStoriesRailCacheKey(viewerId), this.storyRail);
            };

            const storiesRequest = requestStoryRailPart(
                () => colibriAPI().stories().params({ include_suggestions: 0 }).getFrom('rail'),
                currentScope
            ).then(response => {
                if(!currentScope()) return;
                stories = (response.data.data?.items || []).filter(item => item.type === 'story');
                this.nextStoryRailOffset = response.data.data?.meta?.next_offset ?? null;
                applyParts();
                this.storyStoriesFailed = false;
                queueMetric('story_rail_ready', monotonicNow() - startedAt, { category: 'stories' });
            }).catch(error => {
                if(currentScope()) {
                    this.storyStoriesFailed = true;
                    queueMetric('story_rail_failure', monotonicNow() - startedAt, { category: 'stories' });
                }
                throw error;
            });

            const suggestionsRequest = requestStoryRailPart(
                () => colibriAPI().stories().params({ limit: 12, part: 'suggestions' }).getFrom('rail'),
                currentScope
            ).then(response => {
                if(!currentScope()) return;
                suggestions = (response.data.data?.items || []).filter(item => item.type === 'suggestion');
                applyParts();
                this.isLoadingSuggestions = false;
                this.storySuggestionsFailed = false;
                queueMetric('story_suggestions_ready', monotonicNow() - startedAt, { category: 'stories' });
            }).catch(error => {
                if(currentScope()) {
                    this.isLoadingSuggestions = false;
                    this.storySuggestionsFailed = true;
                    queueMetric('story_suggestions_failure', monotonicNow() - startedAt, { category: 'stories' });
                }
                throw error;
            });

            const promise = Promise.allSettled([storiesRequest, suggestionsRequest]).then(results => {
                if(currentScope() && results.every(result => result.status === 'rejected')) {
                    const error = results[0].reason;
                    throw new Error(error?.response?.data?.message || error?.message || 'Unable to load the story rail.');
                }
                if(currentScope() && results.every(result => result.status === 'fulfilled')) {
                    storiesRailLoadedAt = Date.now();
                }
                return this.storyRail;
            }).finally(() => {
                if(storiesRailRequest?.promise === promise) {
                    storiesRailRequest = null;
                }
            });

            storiesRailRequest = { scope, generation, promise };

            return promise;
        },
        loadMoreStoryRail: async function() {
            const offset = this.nextStoryRailOffset;
            if(offset === null || this.isLoadingMoreStories) return;
            const { viewerId, scope, generation } = ensureStoryViewerScope(this);
            this.isLoadingMoreStories = true;
            try {
                const response = await colibriAPI().stories().params({ include_suggestions: 0, offset }).getFrom('rail');
                if(generation !== storyViewerGeneration || scope !== getStoryViewerScope(getStoryViewerId())) return;
                const known = new Set(this.storyRail.filter(item => item.type === 'story').map(item => item.story_uuid));
                const incoming = (response.data.data?.items || []).filter(item => item.type === 'story' && !known.has(item.story_uuid));
                const suggestions = this.storyRail.filter(item => item.type === 'suggestion');
                this.storyRail = [...this.storyRail.filter(item => item.type === 'story'), ...incoming, ...suggestions];
                this.storiesFeed = this.storyRail.filter(item => item.type === 'story');
                this.nextStoryRailOffset = response.data.data?.meta?.next_offset ?? null;
                writeCache(getStoriesRailCacheKey(viewerId), this.storyRail);
            } finally {
                this.isLoadingMoreStories = false;
            }
        },
        fetchStory: async function(storyUUID, { focus = false, append = false } = {}) {
            if(!append && !this.stories.some(story => story.story_uuid === storyUUID)) this.stories = [];
            try {
                const response = await colibriAPI().stories().params(focus ? { focus: 1 } : {}).getFrom(`stories/${storyUUID}`);
                const payload = response.data?.data;
                const incoming = visibleStories(payload?.data || payload);
                this.stories = append && this.stories.some(story => story.story_uuid === storyUUID)
                    ? [...this.stories, ...incoming.filter(story => !this.stories.some(existing => existing.story_uuid === story.story_uuid))]
                    : incoming;
                if(!this.stories.length) throw new Error('This story is no longer available.');
                return this.stories;
            } catch(error) {
                if(!append) this.stories = [];
                throw new Error(error.response?.data?.message || error.message || 'Unable to open this story.');
            }
        },
        deleteStory: async function(storyUUID, frameId) {
            await colibriAPI().stories().with({
                frame_id: frameId
            }).delete('delete').then((response) => {
                const storyData = this.stories.find((storyItem) => {
                    return storyItem.story_uuid === storyUUID;
                });

                if(storyData) {
                    const frameIndex = storyData.relations.frames.findIndex((frameItem) => {
                        return frameItem.id === frameId;
                    });

                    if(frameIndex !== -1) {
                        storyData.relations.frames.splice(frameIndex, 1);
                    }

                    this.stories = this.stories.filter((storyItem) => {
                        return storyItem.relations.frames.length > 0;
                    });
                }

                if(response.data.data) {
                    this.prependFeedItem(response.data.data);
                }
                else {
                    this.removeFeedItem(storyUUID);
                }
            }).catch((error) => {
                if(error.response) {
                    throw new Error(error.response.data.message);
                }
            });
        },
        fetchAndReturnStoryViews: async function(frameId) {
            return await colibriAPI().stories().getFrom(`views/${frameId}`).then((response) => {
                this.applyStoryFrameReactionState(frameId, {
                    likes_count: response.data.meta?.likes_count,
                    reactions_count: response.data.meta?.reactions_count,
                    reactions_summary: response.data.meta?.reactions_summary
                });

                return response.data;
            }).catch((error) => {
                if(error.response) {
                    throw new Error(error.response.data.message);
                }
            });
        },
        toggleStoryReaction: async function(frameId, unifiedId = DEFAULT_STORY_REACTION_ID) {
            return await colibriAPI().stories().with({
                frame_id: frameId,
                unified_id: unifiedId
            }).sendTo('reactions/toggle').then((response) => {
                this.applyStoryFrameReactionState(frameId, response.data.data);

                return response.data.data;
            }).catch((error) => {
                if(error.response) {
                    throw new Error(error.response.data.message);
                }

                throw error;
            });
        },
        toggleStoryLike: async function(frameId) {
            return this.toggleStoryReaction(frameId, DEFAULT_STORY_REACTION_ID);
        },
        recordStoryView: async function(storyUUID, frameId) {
            const frameData = this.stories.find((storyItem) => {
                return storyItem.story_uuid === storyUUID;
            }).relations.frames.find((frameItem) => {
                return frameItem.id === frameId;
            });

            frameData.activity.is_seen = true;
            
            await colibriAPI().stories().with({
                frame_id: frameId
            }).sendTo('views/record').catch((error) => {
                if(error.response) {
                    throw new Error(error.response.data.message);
                }
            });
        }
    }
});

export { useStoriesStore };
