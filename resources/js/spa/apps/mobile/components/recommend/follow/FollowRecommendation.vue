<template>
	<div v-if="followRecommendations.length || state.isLoading || state.loadFailed" class="pt-4 pb-2.5">
		<div class="mb-1 px-4">
			<h5 class="text-lab-pr2 font-semibold text-par-l">
				{{ $t('labels.follow_recommendations') }}
			</h5>
		</div>
		<div v-if="state.isLoading && !followRecommendations.length" class="space-y-3 px-4 py-2" role="status" aria-label="Loading follow suggestions">
			<div v-for="slot in 3" v-bind:key="slot" class="flex animate-pulse items-center gap-3" data-testid="follow-suggestion-skeleton">
				<div class="size-11 rounded-full bg-fill-qt"></div>
				<div class="flex-1 space-y-2"><div class="h-3 w-2/3 rounded bg-fill-qt"></div><div class="h-3 w-1/3 rounded bg-fill-qt"></div></div>
			</div>
		</div>
		<div v-else-if="followRecommendations.length" class="block">
			<PeopleListItem v-for="userData in followRecommendations" v-bind:key="userData.id" v-bind:userData="userData"></PeopleListItem> 
		</div>
		<div v-else-if="state.loadFailed" class="px-4 py-2">
			<button type="button" class="text-par-n text-lab-sc underline" v-on:click="updateFollowRecommendations">{{ $t('labels.retry') }}</button>
		</div>

		<div v-if="followRecommendations.length" class="px-4">
			<RouterLink v-bind:to="{ name: 'explore_people' }" class="text-par-n flex justify-between text-lab-sc cursor-pointer">
				<span class="shrink-0">
					{{ $t('labels.more_suggestions') }}
				</span>
				<span class="shrink-0 size-icon-x-small">
					<SvgIcon name="chevron-right"></SvgIcon>
				</span>
			</RouterLink>
		</div>
	</div>
	<Border height="h-2" opacity="opacity-30"></Border>
</template>

<script>
	import { defineComponent, reactive, onMounted, computed, onUnmounted } from 'vue';
	import { useRecommendStore } from '@M/store/recommend/recommend.store.js';
	import { useAuthStore } from '@M/store/auth/auth.store.js';

	import PeopleListItem from '@M/components/people/PeopleListItem.vue';
	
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

			const updateFollowRecommendations = async () => {
                state.isLoading = ! followRecommendations.value.length;
				state.loadFailed = false;

                try {
                    await recommendStore.fetchFollowRecommendations();
                } catch (error) {
					state.loadFailed = !followRecommendations.value.length;
                    if(error?.response?.status !== 401 && error?.response?.status !== 419) {
                        console.warn('Could not load follow recommendations', error);
                    }
                } finally {
                    state.isLoading = false;
					state.loadFailed = recommendStore.followRecommendationsFailed && !followRecommendations.value.length;
                }
			};

			const handleAccountScopeChanged = (event) => {
				if(event.detail?.viewerId) updateFollowRecommendations();
				else {
					state.isLoading = false;
					state.loadFailed = false;
				}
			};

			onMounted(async () => {
				window.addEventListener('zulors:account-scope-changed', handleAccountScopeChanged);
				await updateFollowRecommendations();
            });

			onUnmounted(() => window.removeEventListener('zulors:account-scope-changed', handleAccountScopeChanged));

			return {
				state: state,
				followRecommendations: followRecommendations,
				updateFollowRecommendations: updateFollowRecommendations,
			};
		},
		components: {
			PeopleListItem: PeopleListItem
		}
	});
</script>
