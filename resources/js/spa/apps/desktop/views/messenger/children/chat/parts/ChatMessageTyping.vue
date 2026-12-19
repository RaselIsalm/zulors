<template>
	<div v-if="isTyping" class="flex items-center px-6 py-2">
		<div class="inline-flex min-h-9 items-center gap-3 rounded-xl border border-bord-pr bg-fill-fv px-3">
			<p class="text-par-s font-normal text-lab-sc">{{ $t('chat.user_is_typing', { name: typingUser.user.name }) }}</p>
			<div class="colibri-primary-animation"></div>
		</div>
	</div>
</template>

<script>
	import { defineComponent, computed } from 'vue';

	export default defineComponent({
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
