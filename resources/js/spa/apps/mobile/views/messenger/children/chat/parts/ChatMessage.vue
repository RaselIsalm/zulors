<template>
	<div data-testid="chat-message" ref="messageRoot" class="chat-message px-4" v-bind:class="[isCompacted ? 'py-0.5' : 'py-1.5']" v-longpress:500.media.message="openMainMenu" @click="handleMessageTap" @contextmenu.prevent.stop="handleMessageContextMenu" v-on:dblclick.stop="reply" v-bind:title="$t('chat.double_click_to_reply')">

        <div class="flex items-end gap-2.5" :class="{ 'flex-row-reverse': isSender }">
            <div v-if="!isSender" class="shrink-0" :class="{ 'opacity-0 pointer-events-none': isCompacted }">
                <Avatar2ExtraSmall class="chat-message-avatar" :avatarSrc="messageUser.avatar_url" />
            </div>
            <div class="chat-bubble-lane group" :class="{ 'chat-bubble-lane--outgoing': isSender, 'chat-bubble-lane--media': hasMedia || hasLinkSnapshot }">
				<div class="chat-bubble" :class="{
                    'border border-bord-pr': !isMediaOnlyMessage,
                    'chat-bubble--outgoing bg-brand-900 text-white': !isMediaOnlyMessage && isSender,
                    'chat-bubble--incoming bg-fill-qt': !isMediaOnlyMessage && !isSender,
                    'chat-bubble--plain': !isMediaOnlyMessage && !hasMedia && !hasLinkSnapshot && !isLocationMessage,
                    'p-1': !isMediaOnlyMessage && (hasMedia || hasLinkSnapshot || isLocationMessage)
				}">

							<AdMessageCard v-if="isNotDeleted && messageData.relations?.ad_context"
                                :card="messageData.relations.ad_context" class="my-1" />

                            <template v-if="hasLinkSnapshot && isNotDeleted && isSharedMedia">
								<div class="w-full mb-1">
									<SharedMediaCard v-bind:snapshot="messageData.relations.link_snapshot"></SharedMediaCard>
								</div>
							</template>
							<template v-else-if="hasLinkSnapshot && isNotDeleted">
								<div class="w-full mb-1">
									<LinkSnapshot class="chat-message-link-snapshot" v-bind:linkSnapshot="messageData.relations.link_snapshot"></LinkSnapshot>
								</div>
							</template>

                            <template v-if="hasMedia && isNotDeleted">
                                <div class="w-full mb-1">
                                    <ChatMediaCard
                                        v-if="['image', 'video'].includes(messageData.type)"
                                        v-bind:messageData="messageData"
                                        variant="mobile"
                                        :message-actions-on-tap="true"
                                        @message-action="openMainMenu"
                                    ></ChatMediaCard>
                            <PendingVideoMessage
                                v-else-if="messageData.type === 'video_circle' && !messageData.relations.media.source_url && !messageData.relations.media.preview_url"
                                :media="messageData.relations.media" />
                            <template v-else-if="messageData.type === 'video_circle'">
						                                        <CircleVideoPlayer
	                                            v-bind:thumbnailUrl="messageData.relations.media.thumbnail_url"
	                                            v-bind:duration="messageData.relations.media.metadata.duration"
                                        v-bind:videoUrl="messageData.relations.media.preview_url || messageData.relations.media.source_url"
                                        :message-actions-on-tap="true"
                                        @message-action="openMainMenu"></CircleVideoPlayer>
	                                    </template>

	                                    <template v-else-if="messageData.type === 'audio'">
                                        <div class="p-1">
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
                                        <MessageDocument v-bind:mediaData="messageData.relations.media"></MessageDocument>
                                    </template>
                                </div>
                            </template>

                            <PendingMediaActions
                                v-if="isPendingOutgoingMessage && hasMedia"
                                :message-data="messageData"
                                :inline-status="['image', 'video'].includes(messageData.type)"
                            />

                            <template v-if="isLocationMessage && isNotDeleted">
                                <div class="w-full mb-1">
                                    <MessageLocation v-bind:locationUrl="messageData.content"></MessageLocation>
                                </div>
                            </template>

							<template v-if="messageData.has_parent">
								<div v-if="replyData" class="mb-1">
								    <button v-if="replyData.id"
								        type="button" :aria-label="$t('chat.show_original_message')" class="block w-full min-w-0 text-start"
								        @click.stop="jumpToChatMediaReply($event, replyData.id)">
								        <ChatMessageReply :reply-data="replyData" />
								    </button>
								    <ChatMessageReply v-else :reply-data="replyData" />
								</div>
								<span v-else class="block px-2 text-cap-s">{{ $t('chat.message_is_deleted') }}</span>
							</template>
							<div>
								<p v-if="messageData.meta?.forwarded_from?.user" class="mb-1 text-cap-m font-medium" v-bind:class="[isSender ? 'text-white/75' : 'text-lab-sc']">
									{{ $t('chat.forwarded_from', { name: messageData.meta.forwarded_from.user.name }) }}
								</p>
								<p class="chat-bubble-text" v-bind:class="[isSender ? 'text-white' : 'text-lab-pr']">
									<template v-if="isNotDeleted && messageData.content && ! isLocationMessage">
										<span v-html="$mdInline(messageData.content)"></span>
                                        <ChatMessageMeta v-if="!isPendingOutgoingMessage && isNotDeleted && !hasMedia && !hasLinkSnapshot && !isLocationMessage && !messageData.relations?.ad_context && messageData.content" :date="messageData.date?.iso"
                    :receipt="isSender ? (isMessageSeen ? 'seen' : isMessageDelivered ? 'delivered' : 'sent') : undefined" inline />
									</template>
									<template v-else-if="! isNotDeleted">
										<span class="text-par-m" v-bind:class="[isSender ? 'text-white opacity-80' : 'text-lab-sc']">
											{{ $t('chat.message_is_deleted') }}
										</span>
									</template>
								</p>
							</div>
							<OutgoingTextState v-if="isPendingOutgoingMessage && !hasMedia" :pending="messageData.meta.local_outgoing" @retry="retryOutgoing" @cancel="cancelOutgoing" />
                <ChatMessageMeta v-if="!isPendingOutgoingMessage && !(isNotDeleted && !hasMedia && !hasLinkSnapshot && !isLocationMessage && !messageData.relations?.ad_context && messageData.content)" :date="messageData.date?.iso"
                    :receipt="isSender ? (isMessageSeen ? 'seen' : isMessageDelivered ? 'delivered' : 'sent') : undefined" />
                </div>
                <button v-if="isNotDeleted && !isPendingOutgoingMessage" type="button"
                    class="chat-message-actions flex min-h-10 min-w-9 items-center justify-center rounded-lg bg-bg-pr text-lab-pr opacity-0 pointer-events-none focus-visible:opacity-100 focus-visible:pointer-events-auto"
                    :class="{ '!opacity-100 !pointer-events-auto': state.mainMenu.status }"
                    data-testid="message-actions-dropdown" :aria-label="$t('chat.message_actions')" :aria-expanded="state.mainMenu.status"
                    @click.stop="openMainMenu" v-longpress:500="openMainMenu" @keydown.esc="state.mainMenu.close()">⋯</button>
                <div v-if="isNotDeleted && hasReactions" class="mt-1 flex" :class="{ 'justify-end': isSender }">
                    <ReactionsViewer class="chat-message-reactions" @add="addReaction" @more="openMoreReactions" :reactions="messageData.relations.reactions" />
                </div>
            </div>
        </div>
    </div>

	<LongPressContextMenu
		v-bind:open="isNotDeleted && state.mainMenu.status"
		v-bind:anchor="state.mainMenu.anchor"
        :align="isSender ? 'end' : 'start'"
		v-bind:actions="contextActions"
		v-on:close="state.mainMenu.close"
		v-on:action="handleContextAction"
		v-on:reaction="addReaction"
		v-on:more="openMoreReactions"
	></LongPressContextMenu>

	<ReactionsPicker v-if="state.reactionMenu.status" v-on:add="addReaction" v-on:close="state.reactionMenu.close"></ReactionsPicker>
</template>

<script>
import { useMessageSelectionGuard } from '@/kernel/vue/composables/chat/use-message-selection-guard.js';
import OutgoingTextState from '@/kernel/vue/components/chat/OutgoingTextState.vue';
	import { defineComponent, toRef, computed, reactive, defineAsyncComponent, ref } from 'vue';
    import { isPendingAudioMessage as isPendingAudioMessageHelper } from '@/kernel/helpers/chat/pending-audio-message.js';
	import { useChatStore } from '@M/store/chats/chat.store';
	import { useAuthStore } from '@M/store/auth/auth.store.js';
	import { useMenu } from '@/kernel/vue/composables/menu/index.js';
	import { colibriEventBus } from '@/kernel/events/bus/index.js';
    import { isMediaOnlyMessage, isSharedMediaSnapshot } from '@/kernel/helpers/chat/message-presentation.js';
    import { useChatMediaViewerStore } from '@/kernel/stores/chat-media-viewer.store.js';

	import Avatar2ExtraSmall from '@M/components/general/avatars/Avatar2ExtraSmall.vue';
	import PrimaryIconButton from '@M/components/inter-ui/buttons/PrimaryIconButton.vue';
	import LongPressContextMenu from '@M/components/general/sheets/LongPressContextMenu.vue';
	import ReactionsViewer from '@/kernel/vue/components/reactions/ReactionsViewer.vue';
	import ReactionsPicker from '@M/views/messenger/children/chat/parts/ReactionsPicker.vue';
	import ChatMessageReply from '@/kernel/vue/components/chat/ChatReplyQuote.vue';
    import ChatMessageMeta from '@/kernel/vue/components/chat/ChatMessageMeta.vue';
    import '@/kernel/vue/components/chat/chat-bubble.css';
    import CircleVideoPlayer from '@/kernel/vue/components/players/CircleVideoPlayer.vue';
    import PendingAudioMessage from '@/kernel/vue/components/players/PendingAudioMessage.vue';
    import AudioPlayer from '@M/components/players/audio/AudioPlayer.vue';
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
				default: false,
			}
		},
		emits: ['delete', 'reply', 'copy', 'forward'],
		setup: function (props, context) {
            useMessageSelectionGuard();
			const chatStore = useChatStore();
			const authStore = useAuthStore();
            const chatMediaViewerStore = useChatMediaViewerStore();

			const userData = computed(() => {
				return authStore.userData;
			});

			const messageData = toRef(props, 'messageData');
			const messageRoot = ref(null);
			const state = reactive({
                mainMenu: { ...useMenu(), anchor: null },
				reactionMenu: useMenu()
			});

			const isSender = computed(() => {
				return userData.value.id == messageData.value.user_id;
			});

			const isNotDeleted = computed(() => {
				return ! messageData.value.meta.is_deleted;
			});

			const messageUser = computed(() => messageData.value.relations.user);
            const hasViewableMedia = computed(() => ['image', 'video', 'video_circle'].includes(messageData.value.type)
                && Boolean(messageData.value.relations?.media?.playback_url || messageData.value.relations?.media?.source_url || messageData.value.relations?.media?.preview_url));

			const reply = () => {
				if(messageData.value.meta?.local_outgoing?.pending) return;
				colibriEventBus.emit('messenger-message:reply', { messageData: messageData.value });
			};
			const copyContent = () => context.emit('copy', messageData.value);
			const forwardMessage = () => context.emit('forward', messageData.value);
			const deleteMessage = () => context.emit('delete', { messageId: messageData.value.id, isSender: isSender.value });
			const openMainMenu = () => { if (isNotDeleted.value && !messageData.value.meta?.local_outgoing?.pending) { state.mainMenu.anchor = messageRoot.value?.querySelector('.chat-bubble')?.getBoundingClientRect?.() || null; state.mainMenu.open(); } };
            const isInteractiveMessageControl = target => Boolean(target?.closest?.('button:not(.chat-media-card), a, input, textarea, select, [role="button"], [contenteditable="true"]'));
            const isMessageContentTarget = target => Boolean(target?.closest?.('.chat-bubble-lane, .chat-message-avatar'));
            const handleMessageTap = event => {
                if (!isMessageContentTarget(event.target) || isInteractiveMessageControl(event.target)) return;
                openMainMenu();
            };
            const handleMessageContextMenu = event => {
                if (!isMessageContentTarget(event.target) || isInteractiveMessageControl(event.target)) return;
                openMainMenu();
            };
            const openMessageMedia = () => {
                const media = messageData.value.relations?.media || {};
                const sourceUrl = media.playback_url || media.source_url || media.preview_url || '';
                if (!sourceUrl) return;
                const isImage = messageData.value.type === 'image';
                chatMediaViewerStore.open({
                    chatId: messageData.value.chat_uuid,
                    messageId: messageData.value.id,
                    messageData: messageData.value,
                    sender: { id: messageUser.value.id, name: messageUser.value.name, avatarUrl: messageUser.value.avatar_url },
                    createdAt: messageData.value.date?.iso || '',
                    media: {
                        id: media.id,
                        type: isImage ? 'image' : 'video',
                        sourceUrl,
                        originalUrl: media.source_url || sourceUrl,
                        thumbnailUrl: media.thumbnail_url || media.poster_url || '',
                        dimensions: media.metadata?.dimensions || null,
                        aspectRatio: media.metadata?.aspect_ratio || null,
                        duration: media.metadata?.duration_seconds || null,
                    },
                    canReply: true,
                    canDownload: /^https?:\/\//i.test(sourceUrl),
                });
            };
			const openMoreReactions = () => { state.mainMenu.close(); state.reactionMenu.open(); };
			const handleContextAction = (actionKey) => {
				state.mainMenu.close();
				switch (actionKey) {
					case 'reply': return reply();
					case 'forward': return forwardMessage();
					case 'copy': return copyContent();
					case 'view': return openMessageMedia();
					case 'delete': return deleteMessage();
					case 'more-reactions': return openMoreReactions();
				}
			};

			return {
                jumpToChatMediaReply,
				isSender: isSender,
				isCompacted: computed(() => props.isCompacted),
				state: state,
				messageRoot: messageRoot,
				isNotDeleted: isNotDeleted,
				isMediaOnlyMessage: computed(() => isMediaOnlyMessage(messageData.value)),
                isLocationMessage: computed(() => {
                    return messageData.value.type === 'location';
                }),
				messageUser: messageUser,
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
				replyData: computed(() => {
					return messageData.value.relations.parent;
				}),
				messageColor: computed(() => {
					return messageData.value.relations.participant.color;
				}),
				reply: reply,
				copyContent: copyContent,
				forwardMessage: forwardMessage,
				addReaction: (reactionId) => {
					if (isNotDeleted.value) {
						state.mainMenu.close();
						state.reactionMenu.close();
						chatStore.addReaction(reactionId, messageData.value.id);
					}
                },
				openMainMenu: openMainMenu,
                handleMessageTap,
                handleMessageContextMenu,
				openMoreReactions: openMoreReactions,
				handleContextAction: handleContextAction,
				deleteMessage: deleteMessage,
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

				hasReactions: computed(() => {
                    return messageData.value.relations.reactions.length;
                }),
				hasLinkSnapshot: computed(() => {
					return messageData.value.relations?.link_snapshot;
				}),
				isSharedMedia: computed(() => {
					return isSharedMediaSnapshot(messageData.value.relations?.link_snapshot);
				}),
				contextActions: computed(() => [
                    ...(hasViewableMedia.value ? [{ key: 'view', iconName: 'eye', textLabel: __t('labels.view') }] : []),
					{ key: 'more-reactions', iconName: 'heart-rounded', textLabel: __t('dd.add_reaction') },
					{ key: 'reply', iconName: 'pencil-line', textLabel: __t('dd.message.reply', { name: messageUser.value.name }) },
					{ key: 'forward', iconName: 'share-06', textLabel: __t('chat.forward_message') },
					{ key: 'copy', iconName: 'copy-06', textLabel: __t('dd.copy_text') },
					{ key: 'delete', iconName: 'trash-04', itemColor: 'text-red-900', textLabel: __t('dd.message.delete_message'), destructive: true }
				]),
				hasViewableMedia,
			};
		},
		components: {
            ChatMessageMeta,
            OutgoingTextState,
            AdMessageCard,
			Avatar2ExtraSmall: Avatar2ExtraSmall,
			PrimaryIconButton: PrimaryIconButton,
			LongPressContextMenu: LongPressContextMenu,
			ReactionsViewer: ReactionsViewer,
			ReactionsPicker: ReactionsPicker,
            CircleVideoPlayer: CircleVideoPlayer,
            ChatMediaCard: ChatMediaCard,
            PendingVideoMessage: PendingVideoMessage,
            PendingAudioMessage: PendingAudioMessage,
            PendingMediaActions: defineAsyncComponent(() => import('@/kernel/vue/components/chat/PendingMediaActions.vue')),
			ChatMessageReply: ChatMessageReply,
			LinkSnapshot: defineAsyncComponent(() => {
                return import('@M/components/media/links/LinkSnapshot.vue');
            }),
            MessageDocument: defineAsyncComponent(() => {
                return import('@M/views/messenger/children/chat/parts/media/MessageDocument.vue');
            }),
            MessageLocation: defineAsyncComponent(() => {
                return import('@M/views/messenger/children/chat/parts/media/MessageLocation.vue');
            }),
            AudioPlayer: AudioPlayer,
			SharedMediaCard: SharedMediaCard,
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
