<template>
	<div class="py-3 border-b border-bord-tr z-50 flex items-center popup-background-pr sticky top-0 cursor-pointer px-4">
		<div class="flex-1 flex items-center justify-center">
			<h5 class="text-lab-sc font-semibold text-par-n">
				{{ $t('labels.new_posts') }} <BadgeCounter color="bg-fill-pr !text-lab-sc" v-bind:count="posts.length"></BadgeCounter>
			</h5>
		</div>
	</div>
</template>

<script>
    import { defineComponent } from 'vue';

	import BadgeCounter from '@D/components/general/counters/BadgeCounter.vue';

	export default defineComponent({
		props: {
			posts: {
				type: Array,
				default: []
			}
		},
		components: {
			BadgeCounter: BadgeCounter
		}
	});
</script>
