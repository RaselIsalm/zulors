<template>
	<TimelineContainer>
		<Toolbar v-on:close="$router.back" v-bind:title="$t(isJobs ? 'job.bookmarks_title' : 'market.bookmarks_title')"></Toolbar>

		<template v-if="state.isLoading">
			<div v-if="isJobs" class="space-y-3 px-4 pt-4">
				<div v-for="item in 3" v-bind:key="`job-bookmark-skeleton-${item}`" class="flex gap-3 rounded-2xl border border-bord-pr p-4">
					<div class="skeleton size-12 shrink-0 rounded-xl"></div>
					<div class="flex-1 space-y-2">
						<div class="skeleton h-5 w-10/12"></div>
						<div class="skeleton h-4 w-6/12"></div>
						<div class="skeleton h-4 w-full"></div>
					</div>
				</div>
			</div>
			<div v-else class="grid grid-cols-2 gap-4 px-4 pt-4">
				<div v-for="item in 6" v-bind:key="`product-bookmark-skeleton-${item}`" class="space-y-2">
					<div class="skeleton aspect-square rounded-xl"></div>
					<div class="skeleton h-4 w-10/12"></div>
					<div class="skeleton h-4 w-7/12"></div>
				</div>
			</div>
		</template>
		<template v-else-if="bookmarks.length">
			<div v-if="isJobs" class="space-y-3 px-4 pb-24 pt-4">
				<RouterLink
					v-for="jobData in bookmarks"
					v-bind:key="jobData.hash_id"
					v-bind:to="{ name: 'jobs_show', params: { job_id: jobData.hash_id } }"
					class="block rounded-2xl border border-bord-pr bg-bg-pr p-4 active:bg-fill-qt"
				>
					<div class="flex gap-3">
						<img v-bind:src="jobData.relations.user.avatar_url" alt="Job publisher" class="size-12 shrink-0 rounded-xl object-cover">
						<div class="min-w-0 flex-1">
							<div class="flex items-start gap-2">
								<h4 class="line-clamp-2 text-par-l font-bold leading-tight text-lab-pr">{{ jobData.title }}</h4>
								<span v-if="jobData.is_urgent" class="shrink-0 rounded-full bg-red-900/10 px-2 py-1 text-cap-l font-bold text-red-900">{{ $t('job.urgent_order') }}</span>
							</div>
							<p class="mt-1 text-par-s font-semibold text-lab-pr2">
								{{ incomeLabel(jobData) }}, {{ jobData.relations.user.name }}
							</p>
							<p class="mt-1 line-clamp-2 text-par-s text-lab-sc" v-html="jobData.overview"></p>
							<p class="mt-2 text-par-s text-lab-sc">{{ jobData.category_name }}, {{ jobData.is_remote ? $t('job.remote_job') : $t('job.office_job') }}</p>
						</div>
					</div>
				</RouterLink>
			</div>
			<div v-else class="columns-2 gap-4 px-4 pb-6 pt-4">
				<RouterLink
					v-for="productData in bookmarks"
					v-bind:key="productData.hash_id"
					v-bind:to="{ name: 'marketplace_show', params: { product_id: productData.hash_id } }"
					class="mb-4 block break-inside-avoid"
				>
					<ContentImage v-bind:src="productData.preview_image_url" alt="Product image" class="mb-2 rounded-xl border border-bord-pr"></ContentImage>
					<h4 class="line-clamp-2 text-par-s font-medium leading-4 text-lab-pr2" v-html="productData.title"></h4>
					<div class="mt-1 flex items-baseline gap-1">
						<span class="text-par-s font-bold text-lab-pr">{{ productPrice(productData) }}</span>
						<span v-if="productData.sale_price" class="text-cap-l text-lab-sc line-through">{{ productData.price.formatted }}</span>
					</div>
					<p class="truncate text-par-s text-lab-sc">{{ productData.relations.merchant.name }}, {{ productData.category_name }}</p>
					<p v-if="productData.location" class="truncate text-cap-l text-lab-sc">
						{{ [productData.location.area, productData.location.city, productData.location.upazila, productData.location.district, productData.location.country].filter(Boolean).join(', ') }}
					</p>
				</RouterLink>
			</div>
		</template>
		<div v-else class="px-4 py-32 text-center text-par-s text-lab-sc">
			{{ $t(isJobs ? 'empty_state.jobs.bookmarks' : 'empty_state.market.bookmarks') }}
		</div>
	</TimelineContainer>
</template>

<script>
	import { computed, defineComponent, onMounted, reactive } from 'vue';
	import { useBookmarksStore } from '@M/store/bookmarks/bookmarks.store.js';
	import Toolbar from '@M/components/layout/Toolbar.vue';
	import TimelineContainer from '@M/components/timeline/feed/TimelineContainer.vue';
	import ContentImage from '@/kernel/vue/components/media/image/ContentImage.vue';

	export default defineComponent({
		props: {
			kind: {
				type: String,
				required: true,
				validator: (value) => ['market', 'job'].includes(value),
			},
		},
		setup(props) {
			const bookmarksStore = useBookmarksStore();
			const state = reactive({ isLoading: true });
			const isJobs = computed(() => props.kind === 'job');
			const bookmarks = computed(() => bookmarksStore.bookmarks);

			bookmarksStore.resetBookmarks();
			onMounted(async () => {
				await bookmarksStore.fetchBookmarks({ type: isJobs.value ? 'jobs' : 'products' });
				state.isLoading = false;
			});

			return {
				state,
				isJobs,
				bookmarks,
				productPrice: (productData) => productData.sale_price ? productData.sale_price.formatted : productData.price.formatted,
				incomeLabel: (jobData) => jobData.is_start_income
					? __t('job.income_from', { amount: jobData.income.formatted })
					: __t('job.income_to', { amount: jobData.income.formatted }),
			};
		},
		components: {
			Toolbar,
			TimelineContainer,
			ContentImage,
		},
	});
</script>
