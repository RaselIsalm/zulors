<template>
	<template v-if="state.isLoading">
		<div class="block">
			<TimelinePublicationSkeleton v-for="i in 3" v-bind:key="i"></TimelinePublicationSkeleton>
		</div>
	</template>
	<template v-else-if="profilePosts.length">
		<div v-if="state.error" role="status" class="flex items-center justify-between gap-4 border-b border-b-bord-pr px-4 py-3 text-par-s text-lab-sc">
			<span>{{ $t('labels.profile_posts_load_failed') }}</span>
			<button type="button" class="shrink-0 font-semibold text-brand-900" v-on:click="retryFirstPage">{{ $t('labels.retry') }}</button>
		</div>
		<VirtualizedPostList
			class="block"
			v-bind:items="profilePosts"
			v-bind:getKey="getProfilePostKey"
			v-bind:estimatedItemHeight="760"
			v-bind:threshold="8"
			v-bind:overscan="2"
		>
			<template v-slot:default="{ item: postData, index }">
				<TimelinePublication
					v-bind:postData="postData"
					v-bind:position="index + 1"
					v-on:delete="handleDeletePost(postData)"
				></TimelinePublication>
			</template>
		</VirtualizedPostList>

		<div v-if="state.isLoadingContent" role="status" class="flex justify-center my-4">
			<div class="colibri-primary-animation"></div>
		</div>
		<div v-else-if="state.loadMoreError" role="alert" class="flex items-center justify-between gap-4 border-t border-t-bord-pr px-4 py-4 text-par-s text-lab-sc">
			<span>{{ $t('labels.profile_posts_load_failed') }}</span>
			<button type="button" class="shrink-0 font-semibold text-brand-900" v-on:click="retryLoadMore">{{ $t('labels.retry') }}</button>
		</div>
	</template>
	<template v-else-if="state.error">
		<div role="alert" class="block py-24 text-center">
			<p class="mb-4 text-par-m text-lab-sc">{{ $t('labels.profile_posts_load_failed') }}</p>
			<button type="button" class="font-semibold text-brand-900" v-on:click="retryFirstPage">{{ $t('labels.retry') }}</button>
		</div>
	</template>
	<template v-else>
		<div class="block py-40">
			<TimelineEmptyState v-if="contentType == 'posts'" v-bind:desc="$t('empty_state.profile.posts.desc')"></TimelineEmptyState>
			<TimelineEmptyState v-else v-bind:desc="$t('empty_state.profile.media.desc')"></TimelineEmptyState>
		</div>
	</template>
</template>

<script>
	import { defineComponent } from 'vue';
	import { useProfileTimeline } from '@/kernel/vue/composables/profile-timeline/index.js';

	import TimelinePublicationSkeleton from '@D/components/timeline/feed/TimelinePublicationSkeleton.vue';
	import TimelinePublication from '@D/components/timeline/feed/TimelinePublication.vue';
	import TimelineEmptyState from '@D/components/timeline/state/TimelineEmptyState.vue';
	import VirtualizedPostList from '@/kernel/vue/components/lists/VirtualizedPostList.vue';

	export default defineComponent({
		props: {
			contentType: {
				type: String,
				default: 'posts'
			},
		},
		setup(props) {
			return useProfileTimeline(props, 'desktop');
		},
		components: {
			TimelinePublication,
			TimelinePublicationSkeleton,
			TimelineEmptyState,
			VirtualizedPostList,
		},
	});
</script>
