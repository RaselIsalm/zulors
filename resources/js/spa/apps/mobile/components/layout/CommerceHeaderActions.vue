<template>
	<div class="relative" v-outside-click="closeMenu" v-on:keydown.esc="closeMenu">
		<PrimaryIconButton
			iconName="plus"
			iconAreaSize="11"
			v-bind:aria-label="$t('labels.more')"
			v-bind:aria-expanded="state.isOpen"
			aria-haspopup="menu"
			v-on:click.stop="toggleMenu"
		></PrimaryIconButton>

		<div
			v-if="state.isOpen"
			role="menu"
			class="absolute right-0 top-full z-[100] mt-2 w-[min(24rem,calc(100vw-1.5rem))] overflow-hidden rounded-2xl border border-bord-pr bg-bg-pr shadow-2xl"
		>
			<a
				v-if="$config('features.business_accounts.enabled')"
				v-bind:href="$getRoute(createRoute)"
				target="_blank"
				rel="noopener"
				role="menuitem"
				class="flex min-h-20 items-center gap-3 border-b border-bord-sc px-4 py-4 text-left hover:bg-fill-qt/50 active:bg-fill-qt"
				v-on:click="closeMenu"
			>
				<span class="size-small-avatar shrink-0 text-lab-pr">
					<SvgIcon v-bind:name="createIcon" type="line" class="size-icon-small"></SvgIcon>
				</span>
				<span class="min-w-0 flex-1 leading-snug">
					<strong class="block text-par-n font-bold text-lab-pr">{{ $t(createTitleKey) }}</strong>
					<span class="block text-par-m text-lab-sc">{{ $t(createDescriptionKey) }}</span>
				</span>
				<SvgIcon name="arrow-up-right" type="line" class="size-icon-normal shrink-0 text-lab-sc"></SvgIcon>
			</a>

			<RouterLink
				v-bind:to="{ name: savedRoute }"
				role="menuitem"
				class="flex min-h-20 items-center gap-3 px-4 py-4 text-left hover:bg-fill-qt/50 active:bg-fill-qt"
				v-on:click="closeMenu"
			>
				<span class="size-small-avatar shrink-0 text-lab-pr">
					<SvgIcon name="bookmark" type="line" class="size-icon-small"></SvgIcon>
				</span>
				<span class="min-w-0 flex-1 leading-snug">
					<strong class="block text-par-n font-bold text-lab-pr">{{ $t(bookmarksTitleKey) }}</strong>
					<span class="block text-par-m text-lab-sc">{{ $t(bookmarksDescriptionKey) }}</span>
				</span>
				<SvgIcon name="arrow-up-right" type="line" class="size-icon-normal shrink-0 text-lab-sc"></SvgIcon>
			</RouterLink>
		</div>
	</div>
</template>

<script>
	import { computed, defineComponent, reactive } from 'vue';
	import PrimaryIconButton from '@M/components/inter-ui/buttons/PrimaryIconButton.vue';

	export default defineComponent({
		props: {
			kind: {
				type: String,
				required: true,
				validator: (value) => ['market', 'job'].includes(value),
			},
		},
		setup(props) {
			const state = reactive({ isOpen: false });
			const closeMenu = () => { state.isOpen = false; };

			return {
				state,
				closeMenu,
				toggleMenu: () => { state.isOpen = !state.isOpen; },
				createRoute: computed(() => props.kind === 'job' ? 'business_jobs_create' : 'business_market_create'),
				createIcon: computed(() => props.kind === 'job' ? 'briefcase-01' : 'shopping-bag-03'),
				createTitleKey: computed(() => `${props.kind}.nav_menu.create_${props.kind === 'job' ? 'job' : 'product'}.title`),
				createDescriptionKey: computed(() => `${props.kind}.nav_menu.create_${props.kind === 'job' ? 'job' : 'product'}.description`),
				bookmarksTitleKey: computed(() => `${props.kind}.nav_menu.bookmarks.title`),
				bookmarksDescriptionKey: computed(() => `${props.kind}.nav_menu.bookmarks.description`),
				savedRoute: computed(() => props.kind === 'job' ? 'saved_jobs' : 'saved_products'),
			};
		},
		components: {
			PrimaryIconButton,
		},
	});
</script>
