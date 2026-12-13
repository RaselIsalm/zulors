<template>
	<PrimaryPillButton
		v-on:click.stop="handleFollow"
		v-bind="$attrs"
		v-bind:isDisabled="isLoading"
		v-bind:buttonText="$t(buttonText)"
		v-bind:buttonRole="relationship.following ? 'stroked' : 'default'"
		v-bind:buttonSize="buttonSize"
	></PrimaryPillButton>
</template>

<script>
	import { defineComponent, computed, ref, watch } from 'vue';
	import { colibriSounds } from '@/kernel/services/sounds/index.js';
	import { getFollowState, isFollowPending, toggleFollow } from '@/kernel/services/follows/state.js';

	import PrimaryPillButton from '@M/components/inter-ui/buttons/PrimaryPillButton.vue';

	export default defineComponent({
		inheritAttrs: false,
		props: {
			followableId: { type: Number, default: 0 },
			followableType: { type: String, default: 'user' },
			relationship: { type: Object, default: () => ({}) },
			buttonSize: { type: String, default: 'md' }
		},
		setup(props) {
			const relationship = ref(getFollowState(props.followableId, props.relationship));
			const isLoading = computed(() => isFollowPending(props.followableId));
			watch(() => props.followableId, () => {
				relationship.value = getFollowState(props.followableId, props.relationship);
			});
			watch(() => props.relationship, (initial) => {
				relationship.value = getFollowState(props.followableId, initial);
			});
			const buttonText = computed(() => {
				if (relationship.value.following) return 'labels.unfollow_button';
				if (relationship.value.requested) return 'labels.follow_requested_button';
				return 'labels.follow_button';
			});

			const handleFollow = async () => {
				if (await toggleFollow(props.followableId, props.relationship)) {
					colibriSounds.uiFeedback();
				}
			};

			return { relationship, isLoading, buttonText, handleFollow };
		},
		components: { PrimaryPillButton }
	});
</script>
