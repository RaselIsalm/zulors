<template>
		<RouterLink v-on:click="markAsRead" v-on:pointerenter="prefetchChat" v-on:focusin="prefetchChat" v-on:touchstart.passive="prefetchChat" v-bind:to="{ name: 'messenger_chat', params: {chat_id: chatData.chat_id } }" class="flex gap-2.5 py-3 items-center px-4" v-bind:class="[hasUnread ? 'bg-green-50/40' : '']">
			<div class="shrink-0 relative">
				<AvatarNormal v-bind:avatarSrc="chatData.chat_info.avatar_url"></AvatarNormal>
				<span v-if="presence?.is_online" class="absolute right-0 bottom-0 size-3 rounded-full bg-green-500 ring-2 ring-bg-pr"></span>
				<span v-else-if="presence?.recent" class="absolute -bottom-1 left-1/2 -translate-x-1/2 rounded-full bg-green-600 px-1.5 py-0.5 text-[10px] leading-none font-semibold text-white ring-2 ring-bg-pr">
					{{ presence.short_label }}
				</span>
			</div>

			<div class="flex-1 overflow-hidden">
				<div class="flex justify-between items-start gap-3">
					<div class="min-w-0">
						<Name v-bind:name="chatData.chat_info.name" v-bind:isVerified="chatData.chat_info.verified"></Name>
					</div>
					<time v-if="chatData.last_message || isTyping" class="shrink-0 text-par-s whitespace-nowrap" v-bind:class="[hasUnread ? 'font-semibold text-green-600' : 'text-lab-sc']">
						{{ chatData.last_activity.time_ago }}
					</time>
				</div>
				<div class="flex items-center justify-between gap-3 mt-0.5">
					<div class="flex-1 overflow-hidden">
						<p class="text-par-m truncate" v-bind:class="[hasUnread ? 'font-semibold text-lab-pr' : 'text-lab-pr2']">
							<template v-if="isTyping">
								<span class="text-green-900 font-medium">
									{{ $t('chat.typing') }}
								</span>
							</template>
							<template v-else-if="chatData.is_deleted">
								{{ $t('chat.message_is_deleted') }}
							</template>
							<template v-else-if="chatData.last_message">
								<span class="truncate" v-html="chatData.last_message"></span>
							</template>
							<template v-else>
								<time class="text-par-s text-lab-sc whitespace-nowrap">
									{{ $t('chat.conversation_started', { time: chatData.last_activity.formatted }) }}
								</time>
							</template>
						</p>
                    <p v-if="chatData.last_ad_title" class="truncate text-xs text-lab-sc">
                        {{ $t('chat.ad_messenger.attribution') }} · {{ chatData.last_ad_title }}
                    </p>
					</div>
					<BadgeCounter color="bg-green-600" v-if="hasUnread" v-bind:count="chatData.unread_messages_count.formatted"></BadgeCounter>
				</div>
			</div>
	</RouterLink>
</template>

<script>
	import { defineComponent, computed, reactive, toRef } from 'vue';
	import { useInboxStore } from '@M/store/chats/inbox.store.js';
	import { useChatStore } from '@M/store/chats/chat.store.js';

	import AvatarNormal from '@M/components/general/avatars/AvatarNormal.vue';
	import BadgeCounter from '@M/components/general/counters/BadgeCounter.vue';

	export default defineComponent({
		props: {
			chatData: {
				type: Object,
				required: true
			}
		},
		setup: function(props) {
			const chatData = toRef(props, 'chatData');
			const inboxStore = useInboxStore();
			const chatStore = useChatStore();

			const state = reactive({
				typing: {
					is_typing: false,
					user: null
				}
			});

			const hasUnread = computed(() => {
				return Number(chatData.value.unread_messages_count?.raw || 0) > 0;
			});

			return {
                typingState: computed(() => inboxStore.typingByChat[chatData.value.chat_id] || {}),
				state: state,
				hasUnread: hasUnread,
				presence: computed(() => {
					return chatData.value.chat_info?.presence || {};
				}),
				isTyping: computed(() => {
					return Boolean(inboxStore.typingByChat[chatData.value.chat_id]?.is_typing);
				}),
				prefetchChat: () => {
					chatStore.prefetchChatForRoute(chatData.value.chat_id);
				},
				markAsRead: () => {
					inboxStore.setActiveChatId(chatData.value.chat_id);
					chatStore.prepareChatForRoute(chatData.value.chat_id, {
						preferCache: true,
						primeChatData: chatData.value
					});

				}
			}
		},
		components: {
			AvatarNormal: AvatarNormal,
			BadgeCounter: BadgeCounter
		}
	});
</script>
