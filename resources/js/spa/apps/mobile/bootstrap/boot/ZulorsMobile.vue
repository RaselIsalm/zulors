<template>
	<SessionLogoutScreen v-if="authStore.logoutStatus" v-bind:status="authStore.logoutStatus" v-on:retry="authStore.logoutUser()" />
	<template v-else-if="appLoading">
		<div class="zulors-boot-shell zulors-boot-shell--mobile" role="status" aria-label="Loading Zulors">
            <img v-bind:src="$embedder('assets.logos.url')" alt="Logo" class="zulors-boot-logo">
        </div>
	</template>
	<template v-else>
		<ApplicationMainLayout v-if="isMainLayout"></ApplicationMainLayout>

		<FlatLayout v-if="isFlatLayout"></FlatLayout>

		<PostEditorLayout v-if="isPostEditorLayout"></PostEditorLayout>

		<MessengerLayout v-if="isMessengerLayout"></MessengerLayout>

		<MobileCallExperienceHost v-if="authStore.authCheck && !appLoading"></MobileCallExperienceHost>
	</template>
</template>

<script>
	import { defineComponent, computed, ref, onMounted, onUnmounted, nextTick, watch, defineAsyncComponent } from 'vue';
	import { useAppStore } from '@M/store/app/app.store.js';
	import { useAuthStore } from '@M/store/auth/auth.store.js';
	import { useTimelineStore } from '@M/store/timeline/timeline.store.js';
	import { useStoriesStore } from '@M/store/stories/stories.store.js';
	const SessionLogoutScreen = defineAsyncComponent(() => import('@/kernel/vue/components/SessionLogoutScreen.vue'));
	import { useRoute, useRouter } from 'vue-router';
	import { Layouts } from '@M/core/constants/layouts.js';
	import { colibriEventBus } from '@/kernel/events/bus/index.js';
	import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
	import BRD from '@/kernel/websockets/brd/index.js';
	import { ensureRealtimeConnection } from '@/kernel/websockets/index.js';
	import { cancelDeferredStartupTask, deferStartupTask, markStartupEvent, signalAppShellReady, signalFirstVisualReadyAfterPaint } from '@/kernel/services/startup/index.js';

	import ApplicationMainLayout from '@M/layouts/ApplicationMainLayout.vue';
	const PostEditorLayout = defineAsyncComponent(() => import('@M/layouts/PostEditorLayout.vue'));
	const MessengerLayout = defineAsyncComponent(() => import('@M/layouts/MessengerLayout.vue'));
	const FlatLayout = defineAsyncComponent(() => import('@M/layouts/FlatLayout.vue'));

	const maxBootScreenMs = 120;

	export default defineComponent({
		setup: function() {
			const route = useRoute();
			const router = useRouter();
			const appStore = useAppStore();
			const authStore = useAuthStore();
			const hasCachedBootstrap = appStore.hydrateCachedBootstrap();
            const applyValidatedShell = event => {
                if (!window.__zulorsPackaged || authStore.logoutStatus || !event.detail?.auth?.user) return;
                appStore.applyBootstrapData({ auth: event.detail.auth, home_feed: null });
                ensureRealtimeConnection();
            };
            window.addEventListener('zulors:shell-validated', applyValidatedShell);
            onUnmounted(() => window.removeEventListener('zulors:shell-validated', applyValidatedShell));
			const timelineStore = useTimelineStore();
			// Keep the boot shell visible until the initial async route has resolved.
			// A cached bootstrap can be ready before the Messenger route chunks are.
			const appLoading = ref(true);
            const rejectShell = () => {
                appLoading.value = true;
                authStore.setUser(null);
            };
            window.addEventListener('zulors:shell-rejected', rejectShell);
            onUnmounted(() => window.removeEventListener('zulors:shell-rejected', rejectShell));
			let realtimeChannel = null;
			let appShellReady = false;
			let initialRouteReady = false;
			let appShellRevealPending = false;
			let bootDeadlineTimer = null;
			let postVisualStartupHandle = null;
			let messengerSyncService = null;
			let messengerSyncPromise = null;
			let mobileBootUnmounted = false;

			const isMessengerRoute = (routeName) => String(routeName ?? '').startsWith('messenger_');

			const isMessengerLaunch = () => isMessengerRoute(route.name)
				|| (typeof window !== 'undefined' && /^\/messenger(?:\/|$)/.test(window.location.pathname));

			const ensureMessengerSync = () => {
				if(messengerSyncService) {
					messengerSyncService.start();
					return Promise.resolve(true);
				}

				if(messengerSyncPromise) return messengerSyncPromise;

				messengerSyncPromise = Promise.all([
					import('@/kernel/vue/composables/chat/use-messenger-sync.js'),
					import('@M/store/chats/chat.store.js')
				]).then(([syncModule, chatModule]) => {
					if(mobileBootUnmounted) return false;

					messengerSyncService = syncModule.createMessengerSyncService(authStore, chatModule.useChatStore());
					messengerSyncService.start();
					return true;
				}).catch((error) => {
					messengerSyncPromise = null;
					markStartupEvent('messenger_sync_start_failed', {
						message: String(error?.message ?? 'unknown')
					});
					return false;
				});

				return messengerSyncPromise;
			};

			const handleStartupVisual = (event) => {
				if(event?.detail?.name !== 'first_visual_ready') return;

				window.removeEventListener('zulors:startup', handleStartupVisual);
				window.setTimeout(() => ensureMessengerSync(), 0);
			};
			window.addEventListener('zulors:startup', handleStartupVisual);

			watch(() => route.name, (routeName) => {
				if(isMessengerRoute(routeName)) ensureMessengerSync();
			});

			if(isMessengerLaunch()) ensureMessengerSync();

			onUnmounted(() => {
				mobileBootUnmounted = true;
				window.removeEventListener('zulors:startup', handleStartupVisual);
				messengerSyncService?.stop();
			});

			const fetchUpdatedPost = async (event) => {
                const hashId = event?.data?.hash_id;

                if(! hashId) {
                    return false;
                }

                try {
                    const response = await colibriAPI().userTimeline().params({ without_comments: 1 }).getFrom(`post/${hashId}`);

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

				if(timelineStore.hydrateBootFeed(window.__zulorsBoot?.packagedFeed ?? appStore.appData?.home_feed ?? null)) {
					return true;
				}

				return timelineStore.hydrateBootFeed(
					window.__zulorsBoot?.isAuthenticated
						? null
						: (window.__zulorsBoot?.sharedFeed ?? null)
					);
			};

			const startupReadyDetail = () => {
				let launchContext = 'browser';
				try {
					launchContext = window.ZulorsStartup?.launchContext?.() || launchContext;
				}
				catch(error) {
					// Startup telemetry may proceed without the native lifecycle bridge.
				}

				return {
					variant: 'mobile',
					launchContext,
					route: route.name ?? null,
					cachedBootstrap: hasCachedBootstrap,
					authenticated: authStore.authCheck,
					homePosts: timelineStore.posts.length
				};
			};

			const runPostVisualStartupTasks = () => {
				postVisualStartupHandle = null;
                primeHomeStories();

				if(authStore.authCheck) {
					ensureRealtimeConnection();
					markStartupEvent('realtime_connect_requested', {
						variant: 'mobile'
					});
				}

				setupRealtimePostUpdates();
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

				if(! initialRouteReady) {
					appShellRevealPending = true;
					return;
				}

				appShellReady = true;
				hydrateInstantHomeFeed();

				appLoading.value = false;

				colibriEventBus.on('auth:logout', logoutUser);

				markStartupEvent('app_shell_revealed', {
					variant: 'mobile',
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

			let primedHomeViewer = null;
			const primeHomeStories = () => {
				const viewer = authStore.userData?.id;
				if(viewer && route.name === 'home_index' && primedHomeViewer !== viewer) {
					primedHomeViewer = viewer;
					if(window.location.pathname === '/' && config('features.story_discovery.enabled', true)) {
						useStoriesStore().fetchStoriesRail({ maxAgeMs: 10000 }).catch(() => {});
					}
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

				const finishInitialRoute = () => {
					if(initialRouteReady) {
						return;
					}

					initialRouteReady = true;

					if(appShellRevealPending) {
						revealAppShell();
					}
				};

				watch(() => route.name, (routeName) => {
					if(routeName === 'bootstrap_error') {
						finishInitialRoute();
					}
				});

				router.isReady().then(finishInitialRoute).catch(() => {
					const recoveryMode = window.__zulorsMobileRouteRecoveryMode;

					if(recoveryMode === 'reload' || recoveryMode === 'fallback') {
						return;
					}

					if(router.currentRoute.value.name === 'bootstrap_error') {
						finishInitialRoute();
						return;
					}

					const returnTo = `${window.location.pathname}${window.location.search}${window.location.hash}`;

					router.replace({
						name: 'bootstrap_error',
						query: {
							reason: 'route_load',
							return_to: returnTo
						}
					}).then(finishInitialRoute).catch(() => {
						window.location.replace('/');
					});
				});

				if(hasCachedBootstrap || authStore.authCheck) {
					markStartupEvent('bootstrap_cache_reused', {
						variant: 'mobile',
						authenticated: authStore.authCheck
					});
					revealAppShell();
				}

				bootDeadlineTimer = window.setTimeout(() => {
					revealAppShell();
				}, maxBootScreenMs);

                try {
                    if(!window.__zulorsPackaged && window.location.pathname === '/') primeHomeStories();
                    const isBootstrapped = await appStore.bootstrapApplication();

					if(authStore.logoutStatus) return;
					if(route.name === 'home_index' && appShellReady) primeHomeStories();

					markStartupEvent('bootstrap_complete', {
						variant: 'mobile',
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

                    console.error('Failed to bootstrap mobile application', error);
					markStartupEvent('bootstrap_failed', {
						variant: 'mobile',
						message: String(error?.message ?? 'unknown')
					});

                    revealAppShell();

                    if (router.currentRoute.value.name !== 'bootstrap_error') {
                        await router.push({ name: 'bootstrap_error' });
                    }
                }
			});

			const logoutUser = () => {
				colibriEventBus.emit('confirmation-modal:open', {
					title: __t('prompt.logout.title'),
					description: __t('prompt.logout.description'),
					confirmButtonText: __t('prompt.logout.confirm'),
					closeOnConfirm: true,
					onConfirm: () => authStore.logoutUser()
				});
			}

			onUnmounted(() => {
				if(bootDeadlineTimer) {
					window.clearTimeout(bootDeadlineTimer);
				}

				cancelDeferredStartupTask(postVisualStartupHandle);

				colibriEventBus.off('auth:logout', logoutUser);

				if(realtimeChannel) {
                    realtimeChannel.stopListening(BRD.getEvent('TIMELINE_POST_UPDATED'));
                }
			});

			const layoutType = computed(() => {
                return route.meta.layout;
            });

			return {
				authStore: authStore,
				appLoading: appLoading,
				isMainLayout: computed(() => {
					return layoutType.value == Layouts.MAIN;
				}),
				isPostEditorLayout: computed(() => {
					return layoutType.value == Layouts.POST_EDITOR;
				}),
				isMessengerLayout: computed(() => {
					return layoutType.value == Layouts.MESSENGER;
				}),
				isFlatLayout: computed(() => {
					return layoutType.value == Layouts.FLAT;
				})
			};
		},
		components: {
			SessionLogoutScreen,
			ApplicationMainLayout: ApplicationMainLayout,
			PostEditorLayout: PostEditorLayout,
			MessengerLayout: MessengerLayout,
			FlatLayout: FlatLayout,
			MobileCallExperienceHost: defineAsyncComponent(() => import('@M/components/calls/MobileCallExperienceHost.vue'))
		}
	});
</script>
