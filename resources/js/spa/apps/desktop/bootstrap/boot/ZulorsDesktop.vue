<template>
    <SessionLogoutScreen v-if="authStore.logoutStatus" v-bind:status="authStore.logoutStatus" v-on:retry="authStore.logoutUser()" />
    <template v-else-if="appLoading">
        <div class="zulors-boot-shell zulors-boot-shell--desktop" role="status" aria-label="Loading Zulors">
            <span class="zulors-boot-corner zulors-boot-corner--left">{{ $t('labels.hi_there') }}</span>
            <span class="zulors-boot-corner zulors-boot-corner--right">{{ $t('labels.one_moment') }}...</span>
            <img v-bind:src="$embedder('assets.logos.url')" alt="Logo" class="zulors-boot-logo">
        </div>
    </template>
    <template v-else>
        <ApplicationMainLayout v-if="isMainLayout"></ApplicationMainLayout>

        <ApplicationMessengerLayout v-else-if="isMessengerLayout"></ApplicationMessengerLayout>

        <ApplicationFlatLayout v-else-if="isFlatLayout"></ApplicationFlatLayout>

        <ApplicationStoriesLayout v-else-if="isStoriesLayout"></ApplicationStoriesLayout>

        <ApplicationInfoLayout v-else-if="isInfoLayout"></ApplicationInfoLayout> 

        <DesktopCallExperienceHost v-if="authStore.authCheck && !appLoading"></DesktopCallExperienceHost>
    </template>

    <NetworkStatusBar></NetworkStatusBar>
</template>

<script>
    import { defineComponent, computed, onMounted, onUnmounted, ref, defineAsyncComponent, nextTick } from 'vue';
    import { useRoute, useRouter } from 'vue-router';
    import { useAppStore } from '@D/store/app/app.store.js';
    import { useAuthStore } from '@D/store/auth/auth.store.js';
    import { useTimelineStore } from '@D/store/timeline/timeline.store.js';
    import { useStoriesStore } from '@D/store/stories/stories.store.js';
    import SessionLogoutScreen from '@/kernel/vue/components/SessionLogoutScreen.vue';
    import { useExploreReelsStore } from '@D/store/explore/reels.store.js';
    import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
    import { colibriEventBus } from '@/kernel/events/bus/index.js';
    import BRD from '@/kernel/websockets/brd/index.js';
    import { ensureRealtimeConnection } from '@/kernel/websockets/index.js';
    import { cancelDeferredStartupTask, deferStartupTask, markStartupEvent, signalAppShellReady, signalFirstVisualReadyAfterPaint } from '@/kernel/services/startup/index.js';

    import { Layouts } from '@D/core/constants/layouts.js';
    
    import ApplicationMainLayout from '@D/layouts/ApplicationMainLayout.vue';
    import NetworkStatusBar from '@D/components/layout/parts/network/NetworkStatusBar.vue';

	const maxBootScreenMs = 120;
    
    export default defineComponent({
        setup: function(_, context) {
            const route = useRoute();
            const router = useRouter();
            const appStore = useAppStore();
            const authStore = useAuthStore();
            const timelineStore = useTimelineStore();
            const reelsStore = useExploreReelsStore();
            const hasCachedBootstrap = appStore.hydrateCachedBootstrap();
            const appLoading = ref(! hasCachedBootstrap);
            let realtimeChannel = null;
            let appShellReady = false;
            let bootDeadlineTimer = null;
            let postVisualStartupHandle = null;
            let reelsWarmupHandle = null;
            let reelsWarmupScheduled = false;

            const layoutType = computed(() => {
                return route.meta.layout;
            });

            window.userInteracted = false;

            const handleUserInteraction = () => {
                window.userInteracted = true;
                removeInteractionListeners();
            };

            const removeInteractionListeners = () => {
                window.removeEventListener('click', handleUserInteraction);
                window.removeEventListener('keydown', handleUserInteraction);
                window.removeEventListener('mousemove', handleUserInteraction);
                window.removeEventListener('touchstart', handleUserInteraction);
            };

            const setupInteractionListeners = () => {
                window.addEventListener('click', handleUserInteraction);
                window.addEventListener('keydown', handleUserInteraction);
                window.addEventListener('mousemove', handleUserInteraction);
                window.addEventListener('touchstart', handleUserInteraction);
            };

            const fetchUpdatedPost = async (event) => {
                const hashId = event?.data?.hash_id;

                if(! hashId) {
                    return false;
                }

                try {
                    const response = await colibriAPI().userTimeline().getFrom(`post/${hashId}`);

                    const updatedPost = response.data.data.post;
                    const feedPost = timelineStore.posts.find((post) => post.hash_id === hashId);

                    if(feedPost?.relations && Array.isArray(updatedPost.relations?.reactions)) {
                        feedPost.relations.reactions = updatedPost.relations.reactions;
                        timelineStore.persistFirstPage();
                    }

                    colibriEventBus.emit('timeline:post-updated', updatedPost);
                } catch (error) {
                    //
                }
            };

            const setupRealtimePostUpdates = () => {
                if(window.ColibriBRD && ! realtimeChannel) {
                    realtimeChannel = window.ColibriBRD.channel(BRD.getChannel('PUBLIC_TIMELINE'));
                    realtimeChannel.listen(BRD.getEvent('TIMELINE_POST_UPDATED'), fetchUpdatedPost);
                }
            };

            const hydrateInstantHomeFeed = () => {
                if(timelineStore.posts.length) {
                    return true;
                }

                if(timelineStore.hydrateBootFeed(appStore.appData?.home_feed ?? null)) {
                    return true;
                }

                return timelineStore.hydrateBootFeed(
                    window.__zulorsBoot?.isAuthenticated
                        ? null
                        : (window.__zulorsBoot?.sharedFeed ?? null)
                    );
            };

            const startupReadyDetail = () => {
                return {
                    variant: 'desktop',
                    route: route.name ?? null,
                    cachedBootstrap: hasCachedBootstrap,
                    authenticated: authStore.authCheck,
                    homePosts: timelineStore.posts.length
                };
            };

            const runPostVisualStartupTasks = () => {
                postVisualStartupHandle = null;

                if(authStore.authCheck) {
                    ensureRealtimeConnection();
                    markStartupEvent('realtime_connect_requested', {
                        variant: 'desktop'
                    });
                }

                setupRealtimePostUpdates();
                scheduleReelsWarmup();
            };

            const schedulePostVisualStartupTasks = () => {
                if(postVisualStartupHandle || typeof window === 'undefined') {
                    return;
                }

                postVisualStartupHandle = deferStartupTask(runPostVisualStartupTasks, 500);

                if(! postVisualStartupHandle) {
                    runPostVisualStartupTasks();
                }
            };

            const revealAppShell = () => {
                if(appShellReady) {
                    return;
                }

                appShellReady = true;
                hydrateInstantHomeFeed();
                primeHomeFeed();

                appLoading.value = false;

                setupInteractionListeners();

                markStartupEvent('app_shell_revealed', {
                    variant: 'desktop',
                    route: route.name ?? null,
                    cachedBootstrap: hasCachedBootstrap,
                    authenticated: authStore.authCheck
                });

                nextTick(() => {
                    window.requestAnimationFrame(() => {
                        const detail = startupReadyDetail();

                        signalAppShellReady(detail);
                        signalFirstVisualReadyAfterPaint(detail);
                        schedulePostVisualStartupTasks();
                    });
                });
            };

            const primeHomeFeed = () => {
                if(authStore.authCheck) {
                    hydrateInstantHomeFeed();
                    timelineStore.warmFirstPage().catch(() => {});
                    if(window.location.pathname === '/' && config('features.story_discovery.enabled', true)) {
                        useStoriesStore().fetchStoriesRail({ maxAgeMs: 10000 }).catch(() => {});
                    }
                }
            };

            const refreshHomeFeedOnResume = () => {
                if(authStore.authCheck && document.visibilityState === 'visible') {
                    timelineStore.warmFirstPage().catch(() => {});
                }
            };

            const clearReelsWarmup = () => {
                if(! reelsWarmupHandle || typeof window === 'undefined') {
                    return;
                }

                if(typeof reelsWarmupHandle === 'number') {
                    window.clearTimeout(reelsWarmupHandle);
                }
                else if('cancelIdleCallback' in window) {
                    window.cancelIdleCallback(reelsWarmupHandle);
                }

                reelsWarmupHandle = null;
            };

            const scheduleReelsWarmup = () => {
                if(reelsWarmupScheduled || ! authStore.authCheck || typeof window === 'undefined') {
                    return;
                }

                reelsWarmupScheduled = true;

                const runWarmup = () => {
                    reelsWarmupHandle = null;
                    reelsStore.prefetchFirstPage().catch(() => {});
                };

                if('requestIdleCallback' in window) {
                    reelsWarmupHandle = window.requestIdleCallback(runWarmup, {
                        timeout: 700
                    });
                }
                else {
                    reelsWarmupHandle = window.setTimeout(runWarmup, 400);
                }
            };

            const finishBootstrap = async (isBootstrapped) => {
                if(bootDeadlineTimer) {
                    window.clearTimeout(bootDeadlineTimer);
                    bootDeadlineTimer = null;
                }

                if (! isBootstrapped) {
                    revealAppShell();
                    return;
                }

                if(route.meta.auth && ! authStore.authCheck) {
                    window.location.href = embedder('routes.user_auth_index');
                    return;
                }

                revealAppShell();
            };

            onMounted(async () => {
                window.addEventListener('online', refreshHomeFeedOnResume);
                document.addEventListener('visibilitychange', refreshHomeFeedOnResume);

                if(hasCachedBootstrap || authStore.authCheck) {
                    markStartupEvent('bootstrap_cache_reused', {
                        variant: 'desktop',
                        authenticated: authStore.authCheck
                    });
                    revealAppShell();
                }

                bootDeadlineTimer = window.setTimeout(() => {
                    revealAppShell();
                }, maxBootScreenMs);

                try {
                    if(window.location.pathname === '/') primeHomeFeed();
                    const isBootstrapped = await appStore.bootstrapApplication();

                    if(authStore.logoutStatus) return;
                    if(route.name === 'home_index') primeHomeFeed();

                    markStartupEvent('bootstrap_complete', {
                        variant: 'desktop',
                        route: route.name ?? null,
                        serverTiming: appStore.lastBootstrapMeta?.serverTiming ?? null,
                        cacheHeader: appStore.lastBootstrapMeta?.cacheHeader ?? null
                    });

                    await finishBootstrap(isBootstrapped);
                } catch (error) {
                    if(bootDeadlineTimer) {
                        window.clearTimeout(bootDeadlineTimer);
                        bootDeadlineTimer = null;
                    }

                    console.error('Failed to bootstrap desktop application', error);
                    markStartupEvent('bootstrap_failed', {
                        variant: 'desktop',
                        message: String(error?.message ?? 'unknown')
                    });

                    revealAppShell();

                    if (router.currentRoute.value.name !== 'bootstrap_error') {
                        await router.push({ name: 'bootstrap_error' });
                    }
                }
            });

            onUnmounted(() => {
                if(bootDeadlineTimer) {
                    window.clearTimeout(bootDeadlineTimer);
                }

                removeInteractionListeners();
                clearReelsWarmup();
                cancelDeferredStartupTask(postVisualStartupHandle);
                window.removeEventListener('online', refreshHomeFeedOnResume);
                document.removeEventListener('visibilitychange', refreshHomeFeedOnResume);

                if(realtimeChannel) {
                    realtimeChannel.stopListening(BRD.getEvent('TIMELINE_POST_UPDATED'));
                }
            });

            return {
                authStore: authStore,
                appLoading: appLoading,
                isMainLayout: computed(() => {
                    return layoutType.value == Layouts.MAIN;
                }),
                isStoriesLayout: computed(() => {
                    return layoutType.value == Layouts.STORIES;
                }),
                isInfoLayout: computed(() => {
                    return layoutType.value == Layouts.INFO;
                }),
                isFlatLayout: computed(() => {
                    return layoutType.value == Layouts.FLAT;
                }),
                isMessengerLayout: computed(() => {
                    return layoutType.value == Layouts.MESSENGER;
                })
            }
        },
        components: {
            SessionLogoutScreen,
            NetworkStatusBar: NetworkStatusBar,
            ApplicationMainLayout: ApplicationMainLayout,
            ApplicationStoriesLayout: defineAsyncComponent(() => {
                return import('@D/layouts/ApplicationStoriesLayout.vue');
            }),
            ApplicationInfoLayout: defineAsyncComponent(() => {
                return import('@D/layouts/ApplicationInfoLayout.vue');
            }),
            ApplicationFlatLayout: defineAsyncComponent(() => {
                return import('@D/layouts/ApplicationFlatLayout.vue');
            }),
            ApplicationMessengerLayout: defineAsyncComponent(() => {
                return import('@D/layouts/ApplicationMessengerLayout.vue');
            }),
            DesktopCallExperienceHost: defineAsyncComponent(() => import('@D/components/calls/DesktopCallExperienceHost.vue'))
        }
    });
</script>
