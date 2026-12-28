import { clearShellSnapshot } from '@/kernel/services/packaged-shell/cache.js';
import { defineStore } from 'pinia';
import { setPublicationAccount } from '@/kernel/services/media/publications/account.js';
import { requestSessionLogout } from '@/kernel/services/session/logout.js';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
import { evictViewerAppCaches, readCacheEntry } from '@/kernel/services/cache/index.js';
import { evictViewerFeedSnapshots, feedSnapshotMaxAgeMs } from '@/kernel/services/cache/feed-cache.js';

const bootstrapCacheKey = 'colibri.mobile.bootstrap.v1';
const bootstrapCacheTtl = feedSnapshotMaxAgeMs;

const useAuthStore = defineStore('mobile_auth_store', {
    state: function() {
        const boot = window.__zulorsBoot;
        const cachedUser = readCacheEntry(bootstrapCacheKey, bootstrapCacheTtl)?.data?.auth?.user ?? null;
        const canReuseCachedUser = boot?.serverAuthenticated !== false
            && (!boot?.serverAuthUserId || String(boot.serverAuthUserId) === String(cachedUser?.id));
        queueMicrotask(() => setPublicationAccount(useAuthStore().user?.id));

		return {
            user: window.__zulorsPackaged
                ? (boot?.serverAuthenticated === false ? null : (boot?.serverAuthUser ?? boot?.packagedUser ?? null))
                : (boot?.serverAuthUser ?? (canReuseCachedUser ? cachedUser : null)),
            logoutStatus: null,
		}
	},
    getters: {
        authCheck: function() {
            return this.user !== null;
        },
        userData: function(state) {
            return this.user;
        }
    },
    actions: {
        setUser: function(userData) {
            const previousUserId = this.user?.id ?? null;
            this.user = userData;
            if (!userData || String(previousUserId ?? '') !== String(userData.id)) clearShellSnapshot();
            window.__zulorsBoot = window.__zulorsBoot || {};
            window.__zulorsBoot.authUserId = userData?.id ?? null;
            window.__zulorsBoot.isAuthenticated = Boolean(userData);
            window.ZulorsStartup?.validateHomePreview?.(String(userData?.id ?? ''));
            setPublicationAccount(userData?.id);

            if(typeof window !== 'undefined' && String(previousUserId ?? '') !== String(userData?.id ?? '')) {
                window.ZulorsStartup?.clearHomePreview?.();
                const initialFeed = window.__zulorsBoot.initialHomeFeed;
                if (initialFeed && initialFeed.viewerId !== String(userData?.id)) {
                    initialFeed.controller.abort();
                    window.__zulorsBoot.initialHomeFeed = null;
                }
                if(window.__zulorsBoot.cachedBootstrap) {
                    window.__zulorsBoot.cachedBootstrap.auth = {
                        ...window.__zulorsBoot.cachedBootstrap.auth,
                        status: Boolean(userData),
                        user: userData ?? null
                    };
                    window.__zulorsBoot.cachedBootstrap.home_feed = null;
                }

                if(previousUserId) {
                    evictViewerAppCaches(previousUserId);
                    evictViewerFeedSnapshots(`user:${previousUserId}`).catch(() => {});
                }

                window.dispatchEvent(new CustomEvent('zulors:account-scope-changed', {
                    detail: { viewerId: userData?.id ?? null }
                }));
            }
        },
        setProperty: function(key, value) {
            this.user[key] = value;
        },
        logoutUser: async function() {
            if(this.logoutStatus === 'pending') return;
            this.logoutStatus = 'pending';

            try {
                await requestSessionLogout(signal => colibriAPI().userAuth().withSignal(signal).sendTo('logout'));
            }
            catch {
                this.logoutStatus = 'failed';
                return;
            }

            this.setUser(null);
            window.location.replace(embedder('routes.user_auth_index'));
        }
    }
});

export { useAuthStore };
