<template>
	<div data-testid="chat-message" v-on:dblclick.stop="replyToMessage" v-bind:title="$t('chat.double_click_to_reply')" class="group px-4 sm:px-6" v-bind:class="[displayMessageControls ? 'bg-brand-900/5' : 'focus-within:bg-fill-fv', isCompacted ? 'py-0.5' : 'py-1.5']" v-on:contextmenu.prevent="toggleMainDropdown" @keydown.esc="state.isDropdownOpen = false; state.isReactionPickerOpen = false">
		<div class="flex items-end gap-2" v-bind:class="[isSender ? 'justify-end' : 'justify-start']">
			<div v-if="! isSender" class="shrink-0 w-small-avatar">
				<AvatarSmall v-if="! isCompacted" class="chat-message-avatar" v-bind:avatarSrc="messageUser.avatar_url"></AvatarSmall>
			</div>

			<div class="min-w-0 flex flex-col" v-bind:class="[isSender ? 'items-end' : 'items-start', hasMedia || hasLinkSnapshot || isLocationMessage ? 'max-w-[78%] xl:max-w-xl' : 'max-w-[78%] xl:max-w-lg']">
				<div v-if="! isSender && ! isCompacted" class="leading-none mb-1 px-1">
					<strong class="text-par-m font-medium" v-bind:style="{ color: messageColor }">
						{{ messageUser.name }} <VerificationBadge v-if="messageUser.verified" size="xs"></VerificationBadge>
					</strong>
				</div>

				<div class="overflow-hidden" v-bind:class="[isMediaOnlyMessage ? 'rounded-xl bg-transparent p-0' : 'rounded-xl border border-bord-pr', !isMediaOnlyMessage && isSender ? 'bg-brand-900 text-white rounded-br-md' : '', !isMediaOnlyMessage && !isSender ? 'bg-fill-qt rounded-bl-md' : '', isMediaOnlyMessage ? 'p-0' : (hasMedia || hasLinkSnapshot || isLocationMessage ? 'p-1' : 'px-3 py-2')]">
					<div v-if="messageData.meta?.forwarded_from?.user" class="mb-1 px-1 text-cap-m font-medium" v-bind:class="[isSender ? 'text-white/75' : 'text-lab-sc']">
						{{ $t('chat.forwarded_from', { name: messageData.meta.forwarded_from.user.name }) }}
					</div>
					<template v-if="messageData.has_parent">
						<div v-if="replyData" class="mb-1">
						    <button v-if="replyData.id"
						        type="button" aria-label="Show original media message" class="block max-w-full text-left"
						        @click.stop="jumpToChatMediaReply($event, replyData.id)">
						        <ChatMessageReply :reply-data="replyData" />
						    </button>
						    <ChatMessageReply v-else :reply-data="replyData" />
						</div>
						<span v-else class="block px-2 text-cap-s">{{ $t('chat.message_is_deleted') }}</span>
					</template>

					<div v-if="isTranslatable && state.isTranslated" class="leading-none mb-1">
						<TextTranslateButton v-on:click="cancelTranslation" v-bind:buttonText="$t('labels.show_untranslated')"></TextTranslateButton>
					</div>

					<div v-if="isNotDeleted && messageContent && ! isLocationMessage" class="text-par-m markdown-text leading-relaxed font-normal break-words" v-bind:class="[isSender ? 'text-white' : 'text-lab-pr2']" v-html="$mdInline(messageContent)"></div>
					<div v-else-if="! isNotDeleted" class="flex">
						<p class="text-par-m leading-snug" v-bind:class="[isSender ? 'text-white opacity-80' : 'text-lab-sc']">
							{{ $t('chat.message_is_deleted') }}
						</p>
					</div>

					<div v-if="isTranslatable && isNotDeleted && state.isTranslated" class="mt-2">
						<TranslationService></TranslationService>
					</div>

                    <template v-if="isLocationMessage && isNotDeleted">
                        <div class="mt-1">
                            <MessageLocation v-bind:locationUrl="messageData.content"></MessageLocation>
                        </div>
                    </template>

					<AdMessageCard v-if="isNotDeleted && messageData.relations?.ad_context"
                        :card="messageData.relations.ad_context" class="my-1" />

                    <template v-if="hasLinkSnapshot && isNotDeleted && isSharedMedia">
						<div class="mt-1 w-full">
							<SharedMediaCard v-bind:snapshot="messageData.relations.link_snapshot"></SharedMediaCard>
						</div>
					</template>

					<template v-else-if="hasLinkSnapshot && isNotDeleted">
						<div class="mt-1 w-full min-w-64 max-w-md">
						<LinkSnapshot class="chat-message-link-snapshot" v-bind:linkSnapshot="messageData.relations.link_snapshot"></LinkSnapshot>
						</div>
					</template>

						<template v-if="hasMedia && isNotDeleted">
                            <ChatMediaCard
                                v-if="['image', 'video'].includes(messageData.type)"
                                v-bind:messageData="messageData"
                                variant="desktop"
                            ></ChatMediaCard>
                            <PendingVideoMessage
                                v-else-if="messageData.type === 'video_circle' && !messageData.relations.media.source_url && !messageData.relations.media.preview_url"
                                :media="messageData.relations.media" />
                            <template v-else-if="messageData.type === 'video_circle'">
								<div class="mt-1">
									<CircleVideoPlayer
										v-bind:thumbnailUrl="messageData.relations.media.thumbnail_url"
										v-bind:duration="messageData.relations.media.metadata.duration"
									v-bind:videoUrl="messageData.relations.media.preview_url || messageData.relations.media.source_url"></CircleVideoPlayer>
								</div>
							</template>
							<template v-else-if="messageData.type === 'audio'">
								<div class="mt-1 min-w-64 max-w-md">
                                    <PendingAudioMessage
                                        v-if="isPendingAudioMessage"
                                        v-bind:mediaItem="audioMediaItem"
                                        v-bind:label="messageUser.name"
                                        v-bind:statusText="pendingAudioStatus"
                                        v-bind:uploadProgress="pendingAudioProgress"></PendingAudioMessage>
									<AudioPlayer
                                        v-else
									    v-bind:mediaItem="audioMediaItem"
								        v-bind:label="messageUser.name"></AudioPlayer>
							    </div>
						    </template>
                        <template v-else-if="messageData.type === 'document'">
                            <div class="mt-1 min-w-64 max-w-md">
                                <MessageDocument v-bind:mediaData="messageData.relations.media"></MessageDocument>
                            </div>
                        </template>
					</template>

                        <PendingMediaActions
                            v-if="isPendingOutgoingMessage && hasMedia"
                            :message-data="messageData"
                                :inline-status="['image', 'video'].includes(messageData.type)"
                        />
				</div>

				<div class="block mt-1" v-if="isNotDeleted && hasReactions">
					<ReactionsViewer class="chat-message-reactions" v-on:add="addReaction" v-bind:reactions="messageData.relations.reactions"></ReactionsViewer>
				</div>

				<OutgoingTextState v-if="isPendingOutgoingMessage && !hasMedia" :pending="messageData.meta.local_outgoing" @retry="retryOutgoing" @cancel="cancelOutgoing" />
                <time v-if="!isPendingOutgoingMessage" :datetime="messageData.date.iso" :title="new Date(messageData.date.iso).toLocaleString()" class="block px-1 text-[11px] text-lab-sc">{{ new Date(messageData.date.iso).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) }}</time>
                <span v-if="isSender && !isPendingOutgoingMessage" class="px-1 text-[10px] opacity-80">{{ isMessageSeen ? $t('chat.status_seen') : isMessageDelivered ? $t('chat.status_delivered') : $t('chat.status_sent') }}</span>
                <div v-if="isSender" class="flex items-center gap-1 mt-0.5 px-1 justify-end">
					<span v-if="isSender && isPendingOutgoingMessage" class="size-4 text-lab-sc" v-bind:aria-label="isQueuedOutgoingMessage ? $t('chat.queued_for_send') : $t('chat.sending_message')">
						<SvgIcon type="line" v-bind:name="isQueuedOutgoingMessage ? 'clock' : 'message-check'"></SvgIcon>
					</span>
					<span :title="$t('chat.status_seen')" :aria-label="$t('chat.status_seen')" role="img" v-else-if="isSender && isMessageSeen" class="size-4 text-brand-900">
						<SvgIcon type="line" name="message-double-check"></SvgIcon>
					</span>
					<span :title="$t('chat.status_delivered')" :aria-label="$t('chat.status_delivered')" role="img" v-else-if="isSender && isMessageDelivered" class="size-4 text-lab-sc">
						<SvgIcon type="line" name="message-double-check"></SvgIcon>
					</span>
								<span :title="$t('chat.status_sent')" :aria-label="$t('chat.status_sent')" role="img" v-else-if="isSender" class="size-4 text-lab-sc">
									<SvgIcon type="line" name="message-check"></SvgIcon>
								</span>
				</div>
			</div>

			<div v-if="isNotDeleted && !isPendingOutgoingMessage" class="shrink-0 inline-flex items-center leading-none self-center transition-opacity" v-bind:class="[isSender ? 'order-first' : '', displayMessageControls ? 'opacity-100 pointer-events-auto' : 'opacity-100 sm:opacity-0 sm:group-hover:opacity-100 sm:group-focus-within:opacity-100']">
				<div class="inline-flex items-center" v-bind:class="[displayMessageControls ? 'visible' : 'invisible group-hover:visible group-focus-within:visible']">
					<div class="shrink-0 transform -scale-x-100">
						<PrimaryIconButton :aria-label="$t('chat.reply_to_message')" v-on:click.stop="replyToMessage" iconName="share-06" iconSize="icon-small" iconType="line"></PrimaryIconButton>
					</div>
					<div class="shrink-0 relative">
						<PrimaryIconButton :aria-label="$t('chat.add_reaction')" v-on:click.stop="openReactionsPicker" iconName="heart-rounded" iconSize="icon-small" iconType="line"></PrimaryIconButton>
						<PrimaryTransition>
							<div class="absolute right-0 top-8 origin-top-left z-20">
								<ReactionsPicker
									v-if="state.isReactionPickerOpen"
									v-on:add="addReaction"
								v-outside-click="closeReactionsPicker"></ReactionsPicker>
							</div>
						</PrimaryTransition>
					</div>
				</div>
				<div class="shrink-0 relative">
					<button type="button" data-testid="message-actions-dropdown" class="min-h-10 min-w-10 text-lab-sc" :aria-label="$t('chat.message_actions')" :aria-expanded="state.isDropdownOpen" @click.stop="toggleMainDropdown" @keydown.esc="state.isDropdownOpen = false">⋯</button>
                    <div class="absolute top-10 right-0 z-50" v-if="state.isDropdownOpen">
						<DropdownMenu v-outside-click="toggleMainDropdown" v-on:click="toggleMainDropdown">
							<DropdownReactions v-on:add="addReaction"></DropdownReactions>
							<DropdownMenuItem v-on:click="openReactionsPicker" iconName="heart-rounded" v-bind:textLabel="$t('dd.add_reaction')"></DropdownMenuItem>

							<template v-if="isTranslatable">
								<DropdownMenuItem v-if="state.isTranslated" v-on:click="cancelTranslation" iconName="translate-01" v-bind:textLabel="$t('dd.show_untranslated')"></DropdownMenuItem>
								<DropdownMenuItem v-else v-on:click="translate" iconName="translate-01" v-bind:textLabel="$t('dd.translate')"></DropdownMenuItem>
							</template>

							<DropdownMenuItem v-on:click="replyToMessage" iconName="pencil-line" v-bind:textLabel="$t('dd.message.reply', { name: messageUser.name })"></DropdownMenuItem>
							<DropdownMenuItem v-on:click="copyMessageText" iconName="type-01" v-bind:textLabel="$t('dd.copy_text')"></DropdownMenuItem>
							<DropdownMenuItem v-on:click="forwardMessage" iconName="share-06" v-bind:textLabel="$t('chat.forward_message')"></DropdownMenuItem>
							<Border/>
							<DropdownMenuItem v-on:click="deleteMessage" itemColor="text-red-900" iconName="trash-04" v-bind:textLabel="$t('dd.message.delete_message')"></DropdownMenuItem>
						</DropdownMenu>
					</div>
				</div>
			</div>
		</div>
	</div>
</template>

<script>
import OutgoingTextState from '@/kernel/vue/components/chat/OutgoingTextState.vue';
	import { defineComponent, ref, computed, reactive, defineAsyncComponent } from 'vue';
    import { isPendingAudioMessage as isPendingAudioMessageHelper } from '@/kernel/helpers/chat/pending-audio-message.js';
	import { useChatStore } from '@D/store/chats/chat.store.js';
	import { useAuthStore } from '@D/store/auth/auth.store.js';
	import { colibriTranslator } from '@/kernel/services/translator/index.js';
    import { isMediaOnlyMessage, isSharedMediaSnapshot } from '@/kernel/helpers/chat/message-presentation.js';
    import { normalizeMessageForDisplay } from '@/kernel/helpers/chat/normalize-message-for-display.js';

	import AvatarSmall from '@D/components/general/avatars/AvatarSmall.vue';
	import PrimaryIconButton from '@D/components/inter-ui/buttons/PrimaryIconButton.vue';
    import DropdownMenu from '@D/components/general/dropdowns/parts/DropdownMenu.vue';
    import DropdownMenuItem from '@D/components/general/dropdowns/parts/DropdownMenuItem.vue';
	import DropdownReactions from '@D/components/general/dropdowns/parts/DropdownReactions.vue';
	import ChatMessageReply from '@D/views/messenger/children/chat/parts/ChatMessageReply.vue';
	import TranslationService from '@D/components/general/TranslationService.vue';
	import TextTranslateButton from '@D/components/inter-ui/buttons/TextTranslateButton.vue';
    import CircleVideoPlayer from '@/kernel/vue/components/players/CircleVideoPlayer.vue';
    import PendingAudioMessage from '@/kernel/vue/components/players/PendingAudioMessage.vue';
    import AudioPlayer from '@D/components/players/audio/AudioPlayer.vue';
    import ChatMediaCard from '@/kernel/vue/components/chat/ChatMediaCard.vue';
    import PendingVideoMessage from '@/kernel/vue/components/players/PendingVideoMessage.vue';
    import { jumpToChatMediaReply } from '@/kernel/services/media/chat-media-presentation.js';
    import AdMessageCard from '@/kernel/vue/components/ads/AdMessageCard.vue';
    import SharedMediaCard from '@/kernel/vue/components/chat/SharedMediaCard.vue';

	export default defineComponent({
		props: {
			messageData: {
				type: Object,
				required: true
			},
			isCompacted: {
				type: Boolean,
				required: true
			}
		},
		emits: ['delete', 'reply', 'copy', 'forward'],
		setup: function (props, context) {
			const state = reactive({
				isDropdownOpen: false,
				isReactionPickerOpen: false,
				isTranslating: false,
				isTranslated: false
			});

			const messageTranslatedContent = ref('');
			const authStore = useAuthStore();
			const chatStore = useChatStore();
			const userData = ref(authStore.userData);
			const messageData = computed(() => normalizeMessageForDisplay(props.messageData));

			const openReactionsPicker = function() {
				state.isDropdownOpen = false;

				if (isNotDeleted.value) {
					debounce(() => {
						state.isReactionPickerOpen = true;
					}, 50);
				}
            }

            const closeReactionsPicker = function() {
                state.isReactionPickerOpen = false;
            }

			const isNotDeleted = computed(() => {
				return !messageData.value.meta.is_deleted;
			});

			const toggleMainDropdown = () => {
				closeReactionsPicker();

			if (isNotDeleted.value && !messageData.value.meta?.local_outgoing?.pending) {
					state.isDropdownOpen = !state.isDropdownOpen;
				}
			}

			const isSender = computed(() => {
				return userData.value.id == messageData.value.user_id;
			});

			return {
                jumpToChatMediaReply,
				state: state,
				isSender: isSender,
				closeReactionsPicker: closeReactionsPicker,
				openReactionsPicker: openReactionsPicker,
				messageData: messageData,
				messageUser: computed(() => {
					return messageData.value.relations.user;
				}),
				messageColor: computed(() => {
					return messageData.value.relations.participant.color;
				}),
				replyData: computed(() => {
					return messageData.value.relations.parent;
				}),
				messageContent: computed(() => {
					return state.isTranslated ? messageTranslatedContent.value : messageData.value.content;
				}),
				toggleMainDropdown: toggleMainDropdown,
				addReaction: (reactionId) => {
                    closeReactionsPicker();

					if (isNotDeleted.value) {
						chatStore.addReaction(reactionId, messageData.value.id);
					}
                },
				displayMessageControls: computed(() => {
					return state.isDropdownOpen || state.isReactionPickerOpen;
				}),
				hasReactions: computed(() => {
                    return messageData.value.relations.reactions.length;
                }),
				hasLinkSnapshot: computed(() => {
					return messageData.value.relations?.link_snapshot;
				}),
				isSharedMedia: computed(() => {
					return isSharedMediaSnapshot(messageData.value.relations?.link_snapshot);
				}),
                audioMediaItem: computed(() => {
                    return messageData.value.relations?.media || null;
                }),
                isPendingAudioMessage: computed(() => {
                    return isPendingAudioMessageHelper(messageData.value);
                }),
				isPendingOutgoingMessage: computed(() => {
					return messageData.value.meta?.local_outgoing?.pending === true;
				}),
				removePendingMedia: uid => chatStore.removeOptimisticMediaByUid(uid),
                retryOutgoing: uid => chatStore.retryPendingTextMessage(uid).catch(error => toastError(error.message)),
                cancelOutgoing: uid => chatStore.cancelPendingTextMessage(uid).catch(error => toastError(error.message)),
                pendingAudioProgress: computed(() => {
                    return Number(messageData.value.meta?.local_audio?.upload_progress || messageData.value.meta?.local_outgoing?.progress || 0);
                }),
                pendingAudioStatus: computed(() => {
                    const stage = messageData.value.meta?.local_audio?.stage || messageData.value.meta?.local_outgoing?.stage;
                    if(stage === 'uploading') {
                        return `Uploading ${Math.max(0, Number(messageData.value.meta?.local_audio?.upload_progress || messageData.value.meta?.local_outgoing?.progress || 0))}%`;
                    }
                    return ['failed', 'expired', 'cancelled', 'auth_required'].includes(stage) ? 'Audio upload needs attention' : 'Processing audio';
                }),
                hasMedia: computed(() => {
                    let mediaData = messageData.value.relations?.media;

                    return (mediaData && ! Array.isArray(mediaData) && Object.keys(mediaData).length > 0);
                }),
				isMediaOnlyMessage: computed(() => isMediaOnlyMessage(messageData.value)),
				isNotDeleted: isNotDeleted,
                isLocationMessage: computed(() => {
                    return messageData.value.type === 'location';
                }),
				isTranslatable: computed(() => {
					return messageData.value.meta.is_translatable;
				}),
				deleteMessage: () => {
					context.emit('delete', {
						messageId: messageData.value.id,
						isSender: isSender.value
					});
                },
				replyToMessage: () => {
					if(messageData.value.meta?.local_outgoing?.pending) return;
					context.emit('reply', messageData.value);
				},
				copyMessageText: () => {
					context.emit('copy', messageData.value);
				},
				forwardMessage: () => {
					context.emit('forward', messageData.value);
				},
				isMessageSeen: computed(() => {
					if(! isSender.value || ! chatStore.otherParticipants?.length) {
						return false;
					}

					if(chatStore.chatData?.is_group) {
						return chatStore.otherParticipants.every(function(p) {
							return p.last_read_message_id >= messageData.value.id;
						});
					}

					return chatStore.otherParticipants.some(function(p) {
						return p.last_read_message_id >= messageData.value.id;
					});
				}),
				isMessageDelivered: computed(() => {
					if(! isSender.value || ! chatStore.otherParticipants?.length) {
						return false;
					}

					const allDelivered = chatStore.otherParticipants.every((participant) => Number(participant.last_delivered_message_id || 0) >= Number(messageData.value.id));
					return allDelivered;
				}),
				isQueuedOutgoingMessage: computed(() => messageData.value.meta?.local_outgoing?.stage === 'queued'),
				translate: async () => {
                    if (state.isTranslating || state.isTranslated) {
                        return false;
                    }

                    state.isTranslating = true;
                    const translatedText = await colibriTranslator().translate(messageData.value.content);

                    if (translatedText) {
                        messageTranslatedContent.value = translatedText;
                        state.isTranslated = true;
                    }

                    state.isTranslating = false;
                },
				cancelTranslation: () => {
                    state.isTranslated = false;
                    messageTranslatedContent.value = '';
                },
			};
		},
		components: {
            OutgoingTextState,
            AdMessageCard,
			AvatarSmall: AvatarSmall,
			DropdownMenu: DropdownMenu,
			DropdownMenuItem: DropdownMenuItem,
			PrimaryIconButton: PrimaryIconButton,
			ChatMessageReply: ChatMessageReply,
			TranslationService: TranslationService,
			TextTranslateButton: TextTranslateButton,
			DropdownReactions: DropdownReactions,
            CircleVideoPlayer: CircleVideoPlayer,
            ChatMediaCard: ChatMediaCard,
            PendingVideoMessage: PendingVideoMessage,
            AudioPlayer: AudioPlayer,
            PendingAudioMessage: PendingAudioMessage,
            PendingMediaActions: defineAsyncComponent(() => import('@/kernel/vue/components/chat/PendingMediaActions.vue')),
			ReactionsPicker: defineAsyncComponent(() => {
                return import('@D/components/reactions/ReactionsPicker.vue');
            }),
			ReactionsViewer: defineAsyncComponent(() => {
                return import('@/kernel/vue/components/reactions/ReactionsViewer.vue');
            }),
			LinkSnapshot: defineAsyncComponent(() => {
                return import('@D/components/media/links/LinkSnapshot.vue');
            }),
            MessageDocument: defineAsyncComponent(() => {
                return import('@D/views/messenger/children/chat/parts/media/MessageDocument.vue');
            }),
			SharedMediaCard: SharedMediaCard,
            MessageLocation: defineAsyncComponent(() => {
                return import('@D/views/messenger/children/chat/parts/media/MessageLocation.vue');
            })
		}
	});
</script>

<style scoped>
	.chat-message-avatar :deep(img) {
		width: 100%;
		height: 100%;
		object-fit: cover;
	}

	.chat-message-link-snapshot {
		border-color: var(--color-bord-pr, rgba(127, 127, 127, 0.18));
		border-radius: 0.75rem;
	}

	.chat-message-reactions :deep(button) {
		gap: 0.25rem;
		min-height: 1.75rem;
		margin-right: 0.375rem;
		margin-bottom: 0.375rem;
		padding: 0.25rem 0.5rem;
		border: 1px solid var(--color-bord-pr, rgba(127, 127, 127, 0.18));
		font-size: var(--text-par-s, 0.8125rem);
		font-weight: 400;
	}

	.chat-message-reactions :deep(img) {
		width: 1.25rem;
		height: 1.25rem;
	}

	.chat-message-reactions :deep(span) {
		margin: 0;
		font-family: var(--font-sans, inherit);
		font-size: var(--text-par-s, 0.8125rem);
	}
</style>
