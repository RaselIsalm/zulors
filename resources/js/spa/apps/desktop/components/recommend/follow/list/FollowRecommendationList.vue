<template>
	<div v-if="followRecommendations.length || state.isLoading || state.loadFailed" class="mb-4">
		<template v-if="state.isLoading && ! followRecommendations.length">
			<div class="space-y-3 py-3" role="status" aria-label="Loading follow suggestions">
				<div v-for="slot in 3" v-bind:key="slot" class="flex animate-pulse items-center gap-3" data-testid="follow-suggestion-skeleton">
					<div class="size-11 rounded-full bg-fill-qt"></div>
					<div class="flex-1 space-y-2"><div class="h-3 w-2/3 rounded bg-fill-qt"></div><div class="h-3 w-1/3 rounded bg-fill-qt"></div></div>
				</div>
			</div>
		</template>
		<template v-else>
			<div class="mb-2">
				<h5 class="text-lab-pr2 font-semibold text-par-l">
					{{ $t('labels.follow_recommendations') }}
				</h5>
			</div>
			<div class="block">
				<FollowListItem v-for="userData in followRecommendations" v-bind:key="userData.id" v-bind:userData="userData"></FollowListItem>
			</div>
			<div>
				<RouterLink v-bind:to="{ name: 'explore_people' }" class="text-par-m hover:underline text-lab-sc cursor-pointer">
					{{ $t('labels.more_suggestions') }}
				</RouterLink>
			</div>
		</template>
		<div v-if="state.loadFailed && !followRecommendations.length" class="pt-2">
			<button type="button" class="text-par-m text-lab-sc underline" v-on:click="updateFollowRecommendations">{{ $t('labels.retry') }}</button>
		</div>
	</div>
</template>

<script>
	import { defineComponent, reactive, onMounted, computed, onBeforeUnmount } from 'vue';
	import { useRecommendStore } from '@D/store/recommend/recommend.store.js';
	import { useAuthStore } from '@D/store/auth/auth.store.js';

	import FollowListItem from '@D/components/recommend/follow/list/FollowListItem.vue';

	export default defineComponent({
		setup: function(props, context) {
			const recommendStore = useRecommendStore();
			const authStore = useAuthStore();

			const state = reactive({
				isLoading: Boolean(authStore.userData?.id && !recommendStore.followRecommendations.length),
				loadFailed: false
			});

			const followRecommendations = computed(() => {
				return recommendStore.followRecommendations;
			});

            var updateInterval = null;
            var updateAttempts = 0;

            const updateFollowRecommendations = async function(options = {}) {
                if(! options.silent) {
                    state.isLoading = true;
                }
                state.loadFailed = false;

                try {
                    await recommendStore.fetchFollowRecommendations();
                } catch (error) {
					state.loadFailed = !followRecommendations.value.length;
                    // Recommendations are optional; an expired guest session must not
                    // leave the sidebar spinner visible forever.
                    if(error?.response?.status !== 401 && error?.response?.status !== 419) {
                        console.warn('Could not load follow recommendations', error);
                    }
                } finally {
                    updateAttempts++;

                    if(updateAttempts > 10) {
                        clearInterval(updateInterval);
                    }

                    state.isLoading = false;
					state.loadFailed = recommendStore.followRecommendationsFailed && !followRecommendations.value.length;
                }
            }

			const handleAccountScopeChanged = (event) => {
				if(event.detail?.viewerId) updateFollowRecommendations();
				else {
					state.isLoading = false;
					state.loadFailed = false;
				}
			};

			onMounted(async () => {
				window.addEventListener('zulors:account-scope-changed', handleAccountScopeChanged);
                if(! followRecommendations.value.length) {
                    await updateFollowRecommendations();
                }
                else {
                    updateFollowRecommendations({ silent: true });
                }

                // Update follow recommendations every 20 minutes.
                updateInterval = setInterval(() => {
                    updateFollowRecommendations({ silent: true });
                }, (1000 * 60 * 20));
			});

			onBeforeUnmount(() => {
				window.removeEventListener('zulors:account-scope-changed', handleAccountScopeChanged);
				if(updateInterval) {
					clearInterval(updateInterval);
				}
			});

			return {
				state: state,
				followRecommendations: followRecommendations,
				updateFollowRecommendations: updateFollowRecommendations,
			};
		},
		components: {
			FollowListItem: FollowListItem
		}
	});
</script>
