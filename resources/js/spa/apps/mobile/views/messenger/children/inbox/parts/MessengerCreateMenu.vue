<template>
	<Teleport to="body">
		<div v-if="isOpen" class="fixed inset-0 z-[1000] flex items-end bg-black/40 p-4" v-on:click.self="$emit('close')" v-on:keydown.esc="$emit('close')">
			<div class="w-full rounded-2xl bg-bg-pr p-4 shadow-xl" role="dialog" aria-modal="true" v-bind:aria-label="$t('chat.new_chat')">
				<div class="mb-3 flex items-center justify-between">
					<h2 class="text-par-l font-semibold text-lab-pr">{{ $t('labels.messages') }}</h2>
					<button type="button" class="flex size-10 items-center justify-center rounded-full text-lab-sc hover:bg-fill-fv" v-on:click="$emit('close')" v-bind:aria-label="$t('labels.close')">
						<SvgIcon name="x-close" classes="size-5" aria-hidden="true"></SvgIcon>
					</button>
				</div>
				<div class="space-y-2">
					<MessengerActionCard v-bind:to="{ name: 'messenger_inbox', query: { new_chat: '1' } }" iconName="message-chat-circle" v-bind:title="$t('chat.new_chat')" v-bind:description="$t('chat.start_chat')" v-on:click="$emit('close')"></MessengerActionCard>
					<MessengerActionCard v-bind:to="{ name: 'messenger_group_create' }" iconName="users-01" v-bind:title="$t('chat.main_menu.group.title')" v-bind:description="$t('chat.main_menu.group.description')" v-on:click="$emit('close')"></MessengerActionCard>
				</div>
			</div>
		</div>
	</Teleport>
</template>

<script setup>
import MessengerActionCard from '@/kernel/vue/components/chat/MessengerActionCard.vue';

defineProps({ isOpen: { type: Boolean, default: false } });
defineEmits(['close']);
</script>
