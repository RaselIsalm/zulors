<template>
	<HeaderSkeleton v-if="state.isLoading && !profileData.id"></HeaderSkeleton>
	<div v-else-if="state.loadFailed" class="flex items-center justify-between gap-4 px-4 py-6 text-par-s text-lab-sc" role="status">
		<span>{{ $t('labels.profile_posts_load_failed') }}</span>
		<button type="button" class="shrink-0 font-semibold text-brand-900" v-on:click="fetchProfile()">{{ $t('labels.retry') }}</button>
	</div>
	<template v-else>
		<div class="mobile-safe-page-start sticky top-0 z-30 bg-bg-pr transition-transform duration-300 will-change-transform"
			v-bind:class="{ '-translate-y-full pointer-events-none': isHeaderHidden }">
			<div class="mb-4 px-4">
				<ProfileControls></ProfileControls>
			</div>
		</div>
		<div class="mb-2">
			<ProfileAvatar></ProfileAvatar>
		</div>
		<div class="mb-2 px-4">
			<ProfileBio></ProfileBio>
		</div>
		<div class="mb-3 px-4 empty:hidden">
			<ProfileOverview></ProfileOverview>
		</div>
		<div class="px-4">
			<ProfileMetrics></ProfileMetrics>
		</div>

		<div v-if="profileData.meta?.permissions?.can_follow || profileData.meta?.permissions?.can_message" class="px-4 py-3">
			<ProfileActions></ProfileActions>
		</div>

		<div v-if="! state.isLoading" class="mobile-safe-sticky-top block bg-bg-pr z-20">
			<ContentTabs>
				<TabsLink v-bind:link="{ name: 'profile_posts' }">
					{{ $t('labels.posts') }}
				</TabsLink>
				<TabsLink v-bind:link="{ name: 'profile_media' }">
					{{ $t('labels.media') }}
				</TabsLink>
				<TabsLink v-bind:link="{ name: 'profile_info' }">
					{{ $t('labels.info') }}
				</TabsLink>
			</ContentTabs>
		</div>
	</template>
	<div class="block border-t border-t-bord-pr">
		<RouterView v-if="!state.isLoading || isTimelineRoute"></RouterView>
	</div>
</template>

<script>
	import { defineComponent, computed, ref, watch, provide, onMounted, onUnmounted, reactive } from 'vue';
	import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
	import { useRoute, useRouter } from 'vue-router';
	import { useInstantRevalidation } from '@/kernel/vue/composables/instant-revalidation/index.js';
	import { readLocalFirstSnapshot, writeLocalFirstSnapshot } from '@/kernel/services/cache/index.js';
	import { useAuthStore } from '@M/store/auth/auth.store.js';
	import { normalizeProfileUsername, isValidProfileUsername } from '@/kernel/support/profile-routing/index.js';
	import { profileHeaderCacheKey, profileHeaderSnapshot } from '@/kernel/services/cache/profile-cache.js';
	import { useAutoHideHeader } from '@M/core/services/auto-hide-header.js';
	import { shouldHydrateCachedProfileSnapshot } from '@M/views/profile/profile-cache.js';

	import HeaderSkeleton from '@M/views/profile/parts/skeletons/HeaderSkeleton.vue';
	import ProfileAvatar from '@M/views/profile/parts/ProfileAvatar.vue';
	import ProfileBio from '@M/views/profile/parts/ProfileBio.vue';
	import ProfileControls from '@M/views/profile/parts/controls/ProfileControls.vue';
	import ProfileOverview from '@M/views/profile/parts/ProfileOverview.vue';
	import ProfileMetrics from '@M/views/profile/parts/ProfileMetrics.vue';
	import ContentTabs from '@M/components/general/tabs/content/ContentTabs.vue';
    import TabsLink from '@M/components/general/tabs/content/parts/TabsLink.vue';
	import DropdownButton from '@M/components/general/dropdowns/DropdownButton.vue';
	import ProfileActions from '@M/views/profile/parts/controls/ProfileActions.vue';

	export default defineComponent({
		props: ['id'],
		setup: function(props) {
			const route = useRoute();
			const router = useRouter();
			const isTimelineRoute = computed(() => ['profile_posts', 'profile_media'].includes(route.name));
			const authStore = useAuthStore();
			const { isHeaderHidden } = useAutoHideHeader();
			let profileRequestId = 0;
			let profileRequest = null;

			const state = reactive({
				isLoading: true,
				loadFailed: false
			});

			const profileId = ref(normalizeProfileUsername(props.id));

			watch(() => { return route.params.id; }, () => {
				const nextProfileId = normalizeProfileUsername(route.params.id);

				if(nextProfileId !== profileId.value) {
					profileId.value = nextProfileId;
					fetchProfile();
				}
			});

			const profileData = ref({});

			provide('profileData', profileData);

			onMounted(async () => {
				profileId.value = normalizeProfileUsername(props.id);

                await fetchProfile();
            });

			const redirectProfileHome = async () => {
				await router.replace({
					name: 'home_index'
				}).catch(() => {});
			};

			const fetchProfile = async (showLoader = true) => {
				const requestId = ++profileRequestId;
				profileRequest?.abort();
				const currentProfileId = normalizeProfileUsername(profileId.value);
				profileId.value = currentProfileId;

				if(! isValidProfileUsername(currentProfileId)) {
					if(showLoader) {
						await redirectProfileHome();
					}

					return;
				}

				const viewer = authStore.userData;
				const viewerId = viewer?.id;
				const request = new AbortController();
				profileRequest = request;
				state.loadFailed = false;
				const cacheKey = profileHeaderCacheKey(viewerId, currentProfileId);
				const cachedProfile = cacheKey
					? readLocalFirstSnapshot(cacheKey, null, 30000, 5 * 60 * 1000).data
					: null;
				const ownProfile = viewerId && normalizeProfileUsername(viewer.username) === currentProfileId
					? { ...viewer, verified: viewer.verification?.status }
					: null;
				const initialProfile = cachedProfile || ownProfile;

				// Background refreshes run when the app returns from a native photo picker.
				// Keep the already-authorized profile object in place until the fresh response
				// arrives; the cache snapshot intentionally omits owner permissions.
				if(initialProfile && shouldHydrateCachedProfileSnapshot(profileData.value, showLoader)) {
					profileData.value = profileHeaderSnapshot(initialProfile);
					state.isLoading = false;
				}
				else if(showLoader) {
					profileData.value = {};
					state.isLoading = true;
				}

				try {
					const response = await colibriAPI().userProfile().params({ id: currentProfileId })
						.withSignal(request.signal).withTimeout(12000).getFrom('profile');
					const freshProfile = response.data.data;

					if(requestId !== profileRequestId || currentProfileId !== profileId.value || viewerId !== authStore.userData?.id) {
						return;
					}

					profileData.value = freshProfile;

					if(cacheKey) {
						writeLocalFirstSnapshot(cacheKey, profileHeaderSnapshot(freshProfile));
					}
				} catch (error) {
					if(requestId !== profileRequestId || request.signal.aborted || viewerId !== authStore.userData?.id) {
						return;
					}

					const unavailable = [401, 403, 404].includes(error?.response?.status);
					if (unavailable) {
						if (cacheKey) {
							try { window.localStorage.removeItem(cacheKey); } catch {}
						}
						profileData.value = {};
						await redirectProfileHome();
					}
					else {
						state.loadFailed = !profileData.value.id;
					}
				} finally {
					if(requestId === profileRequestId) {
						profileRequest = null;
						state.isLoading = false;
					}
				}
			};

			onUnmounted(() => {
				++profileRequestId;
				profileRequest?.abort();
			});

			useInstantRevalidation(async () => {
				await fetchProfile(false);
			}, {
				minDelay: 3000
			});

			return {
				fetchProfile,
				isHeaderHidden: isHeaderHidden,
				state: state,
				profileData: profileData,
				isTimelineRoute: isTimelineRoute
			};
		},
		components: {
			HeaderSkeleton: HeaderSkeleton,
			ProfileAvatar: ProfileAvatar,
			ProfileBio: ProfileBio,
			ProfileOverview: ProfileOverview,
			ProfileMetrics: ProfileMetrics,
			ContentTabs: ContentTabs,
			TabsLink: TabsLink,
			ProfileActions: ProfileActions,
			DropdownButton: DropdownButton,
			ProfileControls: ProfileControls
		}
	});
</script>
