import { saveShellSnapshot } from '@/kernel/services/packaged-shell/cache.js';
import { defineStore } from 'pinia';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
import { evictViewerAppCaches, readLocalFirstSnapshot, writeLocalFirstSnapshot } from '@/kernel/services/cache/index.js';
import {
    evictViewerFeedSnapshots,
    feedSnapshotMaxAgeMs,
} from '@/kernel/services/cache/feed-cache.js';
import { useAuthStore } from '@M/store/auth/auth.store.js';
import { useTimelineStore } from '@M/store/timeline/timeline.store.js';
import {
    isExpiredSessionStatus,
    preserveServerAuthenticatedUser,
    shouldRetryAuthenticatedBootstrap
} from '@/kernel/services/authenticated-bootstrap/index.js';

const bootstrapCacheKey = 'colibri.mobile.bootstrap.v1';
const bootstrapCacheTtl = 1000 * 60 * 15;
const bootstrapCacheMaxAge = feedSnapshotMaxAgeMs;

const wait = (timeout) => {
    return new Promise((resolve) => {
        setTimeout(resolve, timeout);
    });
};

const refreshApplication = () => {
    const refreshUrl = new URL(window.location.href);
    refreshUrl.searchParams.set('bootstrap_refresh', Date.now().toString());

    window.location.replace(refreshUrl.toString());
};

const takeBootBootstrapRequest = async () => {
    if(typeof window === 'undefined' || ! window.__zulorsBoot?.bootstrapRequest) {
        return null;
    }

    const pendingRequest = window.__zulorsBoot.bootstrapRequest;

    try {
        return await pendingRequest;
    }
    finally {
        if(window.__zulorsBoot?.bootstrapRequest === pendingRequest) {
            window.__zulorsBoot.bootstrapRequest = null;
        }
    }
};

const useAppStore = defineStore('mobile_app_store', {
    state: () => {
        const cachedEntry = readLocalFirstSnapshot(bootstrapCacheKey, null, bootstrapCacheTtl, bootstrapCacheMaxAge);

        return {
            appData: window.__zulorsPackaged ? null : (cachedEntry?.data ?? null),
            appDataCachedAt: cachedEntry?.timestamp ?? 0,
            appDataStale: cachedEntry?.isStale ?? false,
            lastBootstrapMeta: null
        };
    },
    actions: {
        hydrateCachedBootstrap: function() {
            const authStore = useAuthStore();
            const boot = window.__zulorsBoot;
            const cachedUser = this.appData?.auth?.user;
            if (boot?.packagedUser && boot?.serverAuthenticated !== false && window.__zulorsPackaged?.session !== 'rejected') {
                authStore.setUser(boot.packagedUser);
                return true;
            }
            const userData = boot?.serverAuthenticated
                ? boot.serverAuthUser ?? (String(cachedUser?.id) === String(boot.serverAuthUserId) ? cachedUser : null)
                : (boot?.serverAuthenticated === false ? null : cachedUser);
            const matchesCache = userData && String(cachedUser?.id) === String(userData.id);
            if(cachedUser && !matchesCache) {
                this.appData = null;
                evictViewerAppCaches(cachedUser.id);
                evictViewerFeedSnapshots(`user:${cachedUser.id}`).catch(() => {});
            }
            const hasUsableHomeFeed = matchesCache && this.appDataCachedAt && ((Date.now() - this.appDataCachedAt) <= bootstrapCacheMaxAge);

            if(userData) {
                authStore.setUser(userData);

                if(hasUsableHomeFeed) {
                    const timelineStore = useTimelineStore();

                    if(! timelineStore.posts.length) {
                        timelineStore.hydrateBootFeed(this.appData?.home_feed ?? null);
                    }
                }

                return true;
            }

            return false;
        },
        applyBootstrapData: function(bootstrapData) {
            const authStore = useAuthStore();

            this.appData = bootstrapData;
            this.appDataCachedAt = Date.now();
            this.appDataStale = false;
            authStore.setUser(bootstrapData?.auth?.user ?? null);

            const timelineStore = useTimelineStore();

            if(! timelineStore.posts.length) {
                timelineStore.hydrateBootFeed(bootstrapData?.home_feed ?? null);
            }

            writeLocalFirstSnapshot(bootstrapCacheKey, bootstrapData);
            saveShellSnapshot({ user: bootstrapData?.auth?.user });
        },
        forgetBootstrapCache: function() {
            try {
                window.localStorage.removeItem(bootstrapCacheKey);
            }
            catch (error) {
                //
            }
        },
        bootstrapApplication: async function() {
            const authStore = useAuthStore();
            const loginUrl = embedder('routes.user_auth_index');
            const retryDelays = [0, 350, 900];
            if (window.__zulorsPackaged) {
                try {
                    const shell = await window.__zulorsPackaged.validation;
                    this.applyBootstrapData({ auth: shell.auth, home_feed: null });
                    return Boolean(shell.auth?.status);
                } catch { return false; }
            }
            const serverAuthenticated = Boolean(
                window.__zulorsBoot?.serverAuthenticated
                || window.__zulorsBoot?.serverAuthUserId
            );

            for (const [attemptIndex, retryDelay] of retryDelays.entries()) {
                if (retryDelay) {
                    await wait(retryDelay);
                }

                try {
                    const prefetchedResponse = attemptIndex === 0
                        ? await takeBootBootstrapRequest()
                        : null;
                    const response = prefetchedResponse ?? await colibriAPI().bootstrap().params({ include_home_feed: 0 }).getFrom('bootstrap');
                    const bootstrapData = response?.data?.data;

                    if(! bootstrapData) {
                        throw Object.assign(new Error('Bootstrap returned an invalid payload'), {
                            response: {
                                status: response?.status ?? 500
                            }
                        });
                    }

                    if(shouldRetryAuthenticatedBootstrap({
                        serverAuthenticated: serverAuthenticated,
                        bootstrapData: bootstrapData,
                        attemptIndex: attemptIndex,
                        attemptCount: retryDelays.length
                    })) {
                        continue;
                    }

                    const resolvedBootstrapData = preserveServerAuthenticatedUser({
                        bootstrapData: bootstrapData,
                        serverAuthenticated: serverAuthenticated,
                        serverAuthUser: window.__zulorsBoot?.serverAuthUser,
                        serverAuthUserId: window.__zulorsBoot?.serverAuthUserId,
                        fallbackUser: authStore.userData ?? this.appData?.auth?.user
                    });

                    this.lastBootstrapMeta = {
                        serverTiming: response?.headers?.['server-timing'] ?? null,
                        cacheHeader: response?.headers?.['x-zulors-home-feed-cache'] ?? null
                    };
                    if(authStore.logoutStatus) return false;
                    this.applyBootstrapData(resolvedBootstrapData);
                    sessionStorage.removeItem('bootstrap-reload-attempted');
                    sessionStorage.removeItem('bootstrap-hard-reload-attempted');

                    return true;
                } catch (error) {
                    if(authStore.logoutStatus) return false;
                    const statusCode = error?.response?.status ?? null;
                    const errorMessage = String(error?.message ?? '').toLowerCase();
                    const isSessionError = isExpiredSessionStatus(statusCode);
                    const isTemporaryServerError = [408, 429, 500, 502, 503, 504].includes(statusCode);
                    const isRecoverableLoadError =
                        errorMessage.includes('load failed') ||
                        errorMessage.includes('failed to fetch dynamically imported module') ||
                        errorMessage.includes('network error') ||
                        error?.name === 'ChunkLoadError';

                    if (isSessionError) {
                        if(serverAuthenticated && isSessionError && attemptIndex < retryDelays.length - 1) {
                            continue;
                        }

                        const preservedBootstrap = preserveServerAuthenticatedUser({
                            bootstrapData: this.appData,
                            serverAuthenticated: serverAuthenticated,
                            serverAuthUser: window.__zulorsBoot?.serverAuthUser,
                            serverAuthUserId: window.__zulorsBoot?.serverAuthUserId,
                            fallbackUser: authStore.userData ?? this.appData?.auth?.user
                        });

                        if (serverAuthenticated && preservedBootstrap?.auth?.user) {
                            this.applyBootstrapData(preservedBootstrap);
                            return true;
                        }

                        const cachedUserId = authStore.userData?.id ?? this.appData?.auth?.user?.id ?? window.__zulorsBoot?.authUserId ?? null;

                        if(cachedUserId) {
                            evictViewerFeedSnapshots(`user:${cachedUserId}`).catch(() => {});
                        }

                        authStore.setUser(null);
                        this.forgetBootstrapCache();
                        window.location.href = loginUrl;
                        return false;
                    }

                    if ((isTemporaryServerError || isRecoverableLoadError) && attemptIndex < retryDelays.length - 1) {
                        continue;
                    }

                    if (isTemporaryServerError && this.appData?.auth?.user) {
                        sessionStorage.removeItem('bootstrap-reload-attempted');
                        sessionStorage.removeItem('bootstrap-hard-reload-attempted');

                        return true;
                    }

                    if (isRecoverableLoadError && ! sessionStorage.getItem('bootstrap-reload-attempted')) {
                        sessionStorage.setItem('bootstrap-reload-attempted', 'true');
                        window.location.reload();
                        return false;
                    }

                    if (isRecoverableLoadError && ! sessionStorage.getItem('bootstrap-hard-reload-attempted')) {
                        sessionStorage.setItem('bootstrap-hard-reload-attempted', 'true');
                        refreshApplication();
                        return false;
                    }

                    sessionStorage.removeItem('bootstrap-reload-attempted');

                    throw error;
                }
            }
        }
    }
});

export { useAppStore };
