<template>
        <div class="h-16 flex justify-between items-center px-6 chat-header-surface">
        <div v-on:click="handleProfileClick" class="inline-flex items-center cursor-pointer leading-none">
			<span class="relative shrink-0">
				<AvatarSmall v-bind:avatarSrc="chatData.chat_info.avatar_url"></AvatarSmall>
				<span v-if="participantStory" class="absolute -inset-1 rounded-full border-2 border-pink-500"></span>
				<span v-if="presence?.is_online" class="absolute right-0 bottom-0 size-2.5 rounded-full bg-green-500 ring-2 ring-bg-pr"></span>
			</span>
			<div class="ml-3">
				<h4 class="text-par-l font-bold mb-1 text-lab-pr">
					<span v-html="chatData.chat_info.name"></span> <VerificationBadge v-if="chatData.chat_info.verified" size="sm"></VerificationBadge>
				</h4>
				<span class="block text-par-s text-lab-sc">
					<template v-if="chatData.is_group">
						{{ $t('chat.participants_count', { count: chatData.chat_info.participants_count?.formatted || 0 }) }}
					</template>
					<template v-else>
						<template v-if="isTyping">
							{{ $t('chat.typing') }}
						</template>
						<template v-else>
							<span v-if="statusText" v-bind:class="[presence?.is_online ? 'text-green-600 font-medium' : '']">
								{{ statusText }}
							</span>
						</template>
					</template>
				</span>
			</div>
		</div>
		<div class="inline-flex gap-2.5">
			<template v-if="chatData.is_group">
				<RouterLink v-bind:to="{ name: 'messenger_group_show', params: { chat_id: chatData.chat_id } }">
					<PrimaryIconButton iconName="info-circle" iconType="line"></PrimaryIconButton>
				</RouterLink>
			</template>
			<template v-else>
				<PrimaryIconButton v-if="canStartCall" v-on:click="startAudioCall" iconName="phone" iconType="line"></PrimaryIconButton>
				<PrimaryIconButton v-on:click="openInfo" iconName="info-circle" iconType="line"></PrimaryIconButton>
			</template>
		</div>
	</div>
    <div v-if="showSoundbar" class="border-t border-bord-card">
        <SoundbarPlayer context="chat"></SoundbarPlayer>
    </div>
</template>

<script>
    import { defineComponent, computed, onMounted, onBeforeUnmount } from 'vue';
	import { useChatStore } from '@D/store/chats/chat.store.js';
	import { useCallStore } from '@D/store/calls/call.store.js';
    import { useStoriesStore } from '@D/store/stories/stories.store.js';
	import { canOpenStory } from '@/kernel/helpers/story/can-open-story.js';
	import { useRouter } from 'vue-router';
    import { useAudioStore } from '@D/store/audio/audio.store.js';
    import { colibriEventBus } from '@/kernel/events/bus/index.js';

	import AvatarSmall from '@D/components/general/avatars/AvatarSmall.vue';
	import PrimaryIconButton from '@D/components/inter-ui/buttons/PrimaryIconButton.vue';
    import SoundbarPlayer from '@D/components/soundbar/SoundbarPlayer.vue';

	export default defineComponent({
		emits: ['open-story'],
		props: {
			typingUser: {
				type: Object,
				default: {
					is_typing: false,
					user: null
				}
			}
		},
		setup: function (props, context) {
			const chatStore = useChatStore();
			const chatData = computed(() => {
				return chatStore.chatData || {};
			});
			const callStore = useCallStore();
			const router = useRouter();
            const audioStore = useAudioStore();
            const storiesStore = useStoriesStore();
			const participantStory = computed(() => {
				if(chatData.value.is_group || chatData.value.type === 'group') return null;
				const participantId = Number(chatData.value.chat_info?.id || 0);
				return (storiesStore.storyRail || []).find((item) =>
					Number(item.user?.id || 0) === participantId && canOpenStory(item)
				) || null;
			});

            onMounted(() => {
                if(! storiesStore.storyRail?.length) {
                    storiesStore.fetchStoriesRail().catch(() => {});
                }
            });

            onMounted(() => {
                colibriEventBus.emit('soundbar:reset');
            });

            onBeforeUnmount(() => {
                colibriEventBus.emit('soundbar:reset');
            });

            const openInfo = () => {
                if(chatData.value.type == 'group') {
                    router.push({ name: 'messenger_group_show', params: {
                        chat_id: chatData.value.chat_id,
                        group_id: chatData.value.chat_info.id
                    }});
                } else {
                    router.push({
                        name: 'messenger_chat_info',
                        params: { chat_id: chatData.value.chat_id }
                    });
                }
            };

			return {
				chatData: chatData,
				participantStory: participantStory,
				isTyping: computed(() => {
					return props.typingUser.is_typing === true;
				}),
				presence: computed(() => {
					return chatData.value.chat_info?.presence || {};
				}),
				statusText: computed(() => {
					const presence = chatData.value.chat_info?.presence || {};

					if(presence.is_online) {
						return __t('labels.active_now');
					}
					else if(presence.recent) {
						return __t('labels.active_minutes_ago', { time: presence.minutes_ago });
					}
					else if(presence.last_seen_at?.time_ago) {
						return __t('labels.last_seen_ago', { time: presence.last_seen_at.time_ago });
					}
					else if(chatData.value.chat_info?.last_active?.formatted) {
						return __t('labels.was_online_at', { time: chatData.value.chat_info.last_active.formatted });
					}

					return '';
				}),
				canStartCall: computed(() => {
					return callStore.canStartCall(chatData.value);
				}),
				startAudioCall: () => {
					callStore.startCall(chatData.value).catch((error) => {
						if(error?.__zulorsSilentCallToast) {
							return;
						}

						toastError(error.message || 'Unable to start audio call.');
					});
				},
				handleProfileClick: () => {
					if(participantStory.value) {
						context.emit('open-story', participantStory.value);

						return;
					}

					openInfo();
				},
				openInfo: openInfo,
                showSoundbar: computed(() => {
                    return audioStore.audioData !== null;
                })
			};
		},
		components: {
			AvatarSmall: AvatarSmall,
			PrimaryIconButton: PrimaryIconButton,
			SoundbarPlayer: SoundbarPlayer
		}
	});
</script>

<style scoped>
    .chat-header-surface {
        background: var(--color-bg-pr, var(--bg-pr, #fff));
    }
</style>
