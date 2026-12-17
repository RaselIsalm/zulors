<template>
	<div v-if="isTyping" class="flex items-center px-4 gap-2 py-1.5">
		<Avatar2ExtraSmall class="chat-message-avatar" v-bind:avatarSrc="typingUser.user.avatar_url"></Avatar2ExtraSmall>
		<div class="flex min-h-9 min-w-12 items-center justify-center rounded-xl border border-bord-pr bg-fill-fv px-3">
			<div class="colibri-primary-animation"></div>
		</div>
	</div>
</template>

<script>
	import { defineComponent, computed } from 'vue';
	import Avatar2ExtraSmall from '@M/components/general/avatars/Avatar2ExtraSmall.vue';

	export default defineComponent({
		components: {
			Avatar2ExtraSmall: Avatar2ExtraSmall
		},
		props: {
			typingUser: {
				type: Object,
				default: {
					is_typing: false,
					user: null
				}
			}
		},
		setup: function (props) {
			return {
				isTyping: computed(() => {
					return props.typingUser.is_typing === true;
				})
			};
		}
	});
</script>

<style scoped>
	.chat-message-avatar :deep(img) {
		width: 100%;
		height: 100%;
		object-fit: cover;
	}
</style>
