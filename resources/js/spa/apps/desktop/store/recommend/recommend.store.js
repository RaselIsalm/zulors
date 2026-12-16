import { defineStore } from 'pinia';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
import { readCache, writeCache } from '@/kernel/services/cache/index.js';
import { useAuthStore } from '@D/store/auth/auth.store.js';
import { queueMetric } from '@/kernel/services/performance/index.js';

const followRecommendationsCacheTtl = 1000 * 60 * 60 * 24;
let followRecommendationsRequest = null;
let followRecommendationsStore = null;
let recommendationEventsInstalled = false;
let recommendationRequestSequence = 0;
let activeViewerScope = null;

const getFollowRecommendationsCacheKey = function(viewerId = undefined) {
    const resolvedViewerId = viewerId === undefined ? useAuthStore().userData?.id : viewerId;

    return `colibri.desktop.recommend.follow.v1.${resolvedViewerId || 'guest'}`;
};

const revalidateRecommendations = (store, userId = 0) => {
    if(userId) {
        store.followRecommendations = store.followRecommendations.filter((userData) => Number(userData.id) !== Number(userId));
    }

    recommendationRequestSequence++;
    followRecommendationsRequest = null;
    store.followRecommendationsFailed = false;
    store.fetchFollowRecommendations();
};

const installRecommendationEvents = (store) => {
    followRecommendationsStore = store;

    if(recommendationEventsInstalled || typeof window === 'undefined') {
        return;
    }

    recommendationEventsInstalled = true;
    window.addEventListener('zulors:follow-state-changed', (event) => {
        const detail = event.detail || {};
        const userId = Number(detail.userId || 0);
        const currentStore = followRecommendationsStore;

        if(! currentStore || ! userId) {
            return;
        }

        if(detail.following || detail.requested) {
            currentStore.followRecommendations = currentStore.followRecommendations.filter((userData) => Number(userData.id) !== userId);
        }

        revalidateRecommendations(currentStore);
    });
    window.addEventListener('zulors:recommendations-invalidated', (event) => {
        const userId = Number(event.detail?.userId || 0);
        const currentStore = followRecommendationsStore;

        if(currentStore && userId) {
            revalidateRecommendations(currentStore, userId);
        }
    });
    window.addEventListener('zulors:account-scope-changed', (event) => {
        const currentStore = followRecommendationsStore;

        if(! currentStore) {
            return;
        }

        const viewerId = event.detail?.viewerId ?? null;
        activeViewerScope = String(viewerId || 'guest');
        recommendationRequestSequence++;
        followRecommendationsRequest = null;
        currentStore.followRecommendations = readCache(getFollowRecommendationsCacheKey(viewerId), [], followRecommendationsCacheTtl);
        currentStore.followRecommendationsFailed = false;
        if(viewerId) currentStore.fetchFollowRecommendations();
    });
};

const useRecommendStore = defineStore('recommend_store', {
	state: function() {
		return {
            lastUpdate: null,
			followRecommendations: readCache(getFollowRecommendationsCacheKey(), [], followRecommendationsCacheTtl),
			followRecommendationsFailed: false,
		}
	},
    getters: {
    },
    actions: {
		fetchFollowRecommendations: function() {
            installRecommendationEvents(this);

            const viewerId = useAuthStore().userData?.id ?? null;
            const viewerScope = String(viewerId || 'guest');

            if(activeViewerScope !== viewerScope) {
                activeViewerScope = viewerScope;
                recommendationRequestSequence++;
                followRecommendationsRequest = null;
                this.followRecommendations = readCache(getFollowRecommendationsCacheKey(viewerId), [], followRecommendationsCacheTtl);
                this.followRecommendationsFailed = false;
            }

            if(!viewerId) return Promise.resolve(this.followRecommendations);

            if(followRecommendationsRequest) {
                return followRecommendationsRequest;
            }

            const startedAt = performance.now();
            this.followRecommendationsFailed = false;
            const requestSequence = ++recommendationRequestSequence;
            const cacheKey = getFollowRecommendationsCacheKey(viewerId);
            followRecommendationsRequest = colibriAPI().recommendations().getFrom('follow').then((response) => {
				if(requestSequence !== recommendationRequestSequence || activeViewerScope !== viewerScope) {
					return this.followRecommendations;
				}

				this.followRecommendations = response.data.data;
                this.followRecommendationsFailed = false;
                writeCache(cacheKey, this.followRecommendations);
                queueMetric('recommendations_ready', performance.now() - startedAt, { category: 'profile' });

                return this.followRecommendations;
			}).catch(() => {
				if(requestSequence === recommendationRequestSequence && activeViewerScope === viewerScope) {
					this.followRecommendationsFailed = true;
					queueMetric('recommendations_failure', performance.now() - startedAt, { category: 'profile' });
				}
                return this.followRecommendations;
			}).finally(() => {
                if(requestSequence === recommendationRequestSequence) {
                    followRecommendationsRequest = null;
                }
			});

            return followRecommendationsRequest;
		}
    }
});

export { useRecommendStore };
