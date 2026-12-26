<template>
	<div class="chat-layout fixed inset-0 bg-bg-pr">
		<div class="chat-header-wrapper shrink-0">
			<ChatHeader v-if="hasChatData" v-on:close="$router.push({ name: 'messenger_inbox' })" v-on:open-story="openStory" v-bind:chatData="chatData" v-bind:typingUser="state.typing"></ChatHeader>
			<div v-else class="chat-header mobile-safe-chat-header flex items-center leading-none gap-2.5">
				<button type="button" class="size-10 flex items-center justify-center text-lab-pr" v-on:click="$router.push({ name: 'messenger_inbox' })">
					<SvgIcon type="line" name="chevron-left" classes="size-icon-medium"></SvgIcon>
				</button>
				<span class="text-par-m text-lab-pr">{{ $t('labels.message') }}</span>
				<div class="size-10 shrink-0"></div>
			</div>
            <Soundbar v-if="hasChatData"></Soundbar>
            <Border></Border>
		</div>
		<div class="chat-messages-container" ref="messagesHistoryContainer" v-on:scroll.passive="handleHistoryScroll" v-on:wheel.passive="cancelPendingBottom" v-on:touchstart.passive="cancelPendingBottom" v-on:load.capture="handleMediaSettled" v-on:loadedmetadata.capture="handleMediaSettled" v-on:canplay.capture="handleMediaSettled">
			<div v-if="chatMessages.length" class="flex min-h-full flex-col justify-end py-4">
				<VirtualChatHistory :key="historyChatId" ref="virtualHistory" :messages="chatMessages" :scroll-container="messagesHistoryContainer" v-slot="{ message: messageData, index: messageIndex }">
					<div v-if="messageData.id === firstUnreadId" class="my-3 border-y border-bord-pr py-2 text-center text-xs text-brand-900" role="status">{{ $t('chat.unread_messages') }}</div>
                                        <ChatDateSeparator
						v-if="showDateSeparator(messageIndex)"
						v-bind:dateValue="messageData.date.iso"
					></ChatDateSeparator>
					<ChatMessage v-on:delete="handleMessageDelete"
						v-on:copy="handleMessageCopy"
						v-on:forward="handleMessageForward"
						v-bind:isCompacted="isCompacted(messageIndex)"
					v-bind:messageData="messageData"
					></ChatMessage>
				</VirtualChatHistory>
				<ChatMessageTyping v-bind:typingUser="state.typing"></ChatMessageTyping>
			</div>
			<div v-else-if="state.isLoading" class="flex h-full items-center justify-center py-4">
				<p class="text-par-s text-lab-sc">{{ $t('labels.loading') }}...</p>
			</div>
			<div v-else-if="state.fetchError" class="flex h-full flex-col items-center justify-center gap-3 px-4 py-4 text-center" role="alert">
				<p class="text-par-s text-lab-sc">{{ state.fetchError }}</p>
				<button type="button" class="underline text-par-s text-brand-900" @click="retryChat">Try again</button>
			</div>
			<div v-else class="flex h-full items-center justify-center py-4">
				<p class="text-par-s text-lab-sc">
					{{  $t('chat.no_messages_found') }}
				</p>
			</div>
		</div>
		<button v-if="!shouldStickToBottom || hasMoreNewer" type="button" class="absolute right-4 bottom-24 z-30 rounded-full border border-bord-pr bg-bg-pr px-4 py-3 text-par-s text-lab-pr shadow-lg" @click="jumpToLatest">{{ $t('chat.jump_latest') }} ↓</button>
                <div class="chat-input-footer shrink-0">
            <ChatEditorLock v-if="isEditorBlocked"></ChatEditorLock>
			<AdMessageComposer v-else-if="canRenderEditor && adMessageEntry" :key="adMessageEntry.adId" :entry="adMessageEntry"
                @dismiss="dismissAdMessage" @sent="receiveAdMessage" />
            <ChatEditor v-else-if="canRenderEditor" v-on:typing="handleMessageTyping"></ChatEditor>
			<div v-else class="relative z-20 pb-3 px-4 pt-3"></div>
		</div>
	</div>
	<ForwardMessageDialog
		v-bind:isOpen="Boolean(state.forwardSource)"
		v-bind:chats="chatsHistory"
		v-bind:sourceMessage="state.forwardSource"
		v-bind:isSubmitting="state.isForwarding"
		v-on:close="state.forwardSource = null"
		v-on:confirm="forwardToChat"></ForwardMessageDialog>
</template>

<style scoped>
	.chat-layout {
		display: flex;
		flex-direction: column;
		height: var(--app-viewport-height, 100dvh);
		min-height: var(--app-viewport-height, 100dvh);
		box-sizing: border-box;
		overflow: hidden;
		position: fixed;
		inset: 0;
		background: var(--color-bg-pr, var(--bg-pr, #f8f8f8));
		margin: 0;
		padding: 0;
	}

	.chat-header-wrapper,
	.chat-input-footer {
		flex-shrink: 0;
		box-sizing: border-box;
		background: var(--color-bg-pr, var(--bg-pr, #ffffff));
	}

	.chat-header-wrapper {
		position: sticky;
		top: 0;
		z-index: 25;
		padding-top: var(--mobile-safe-top, env(safe-area-inset-top, 0px));
	}

	.chat-input-footer {
		padding-bottom: var(--chat-safe-bottom-inset, var(--mobile-safe-bottom, env(safe-area-inset-bottom, 0px)));
	}

	.chat-messages-container {
		flex: 1;
		min-height: 0;
		overflow-y: auto;
		overflow-x: hidden;
		-webkit-overflow-scrolling: touch;
		overflow-scrolling: touch;
		overscroll-behavior: contain;
	}

	.chat-header {
		position: sticky;
		top: 0;
		z-index: 50;
		flex-shrink: 0;
	}

	@supports not (height: 100dvh) {
		.chat-layout {
			height: var(--app-viewport-height, 100vh);
			min-height: var(--app-viewport-height, 100vh);
		}
	}
</style>

<script>
import VirtualChatHistory from '@/kernel/vue/components/chat/VirtualChatHistory.vue';
	import { defineComponent, reactive, ref, computed, onMounted, nextTick, onUnmounted, watch } from 'vue';

	import AdMessageComposer from '@/kernel/vue/components/ads/AdMessageComposer.vue';
    import { getAdMessageEntry } from '@/kernel/services/ads/messenger.js';
    import { useRoute, useRouter } from 'vue-router';
	import { colibriSounds } from '@/kernel/services/sounds/index.js';
	import { useChatStore } from '@M/store/chats/chat.store.js';
	import { useAuthStore } from '@M/store/auth/auth.store.js';
	import { useCallStore } from '@M/store/calls/call.store.js';
	import BRD from '@/kernel/websockets/brd/index.js';
	import { colibriEventBus } from '@/kernel/events/bus/index.js';
	import { useInstantRevalidation } from '@/kernel/vue/composables/instant-revalidation/index.js';

	import ChatMessage from '@M/views/messenger/children/chat/parts/ChatMessage.vue';
	import ChatHeader from '@M/views/messenger/children/chat/parts/ChatHeader.vue';
	import ChatEditor from '@M/views/messenger/children/chat/parts/ChatEditor.vue';
	import ChatMessageTyping from '@M/views/messenger/children/chat/parts/ChatMessageTyping.vue';
	import Soundbar from '@M/components/soundbar/Soundbar.vue';
	import ChatEditorLock from '@M/views/messenger/children/chat/parts/ChatEditorLock.vue';
	import ForwardMessageDialog from '@/kernel/vue/components/chat/ForwardMessageDialog.vue';
	import ChatDateSeparator from '@/kernel/vue/components/chat/ChatDateSeparator.vue';
    import { messageDateGroup } from '@/kernel/helpers/chat/message-presentation.js';
    import { canOpenStory } from '@/kernel/helpers/story/can-open-story.js';
	import { hasConversationDetails } from '@/kernel/helpers/chat/chat-data-readiness.js';

	export default defineComponent({
		setup: function() {
			const route = useRoute();
            const dismissedAd = ref(null);
            const adMessageEntry = computed(() => {
                const adId = route.query.from_ad;
                const chatId = route.params.chat_id;
                return adId && dismissedAd.value !== `${chatId}:${adId}` ? getAdMessageEntry(chatId, adId) : null;
            });
            const dismissAdMessage = () => {
                dismissedAd.value = `${route.params.chat_id}:${route.query.from_ad}`;
                const query = { ...route.query };
                delete query.from_ad;
                router.replace({ name: route.name, params: route.params, query });
            };
            const receiveAdMessage = (message) => {
                if (message.chat_uuid !== route.params.chat_id) return;
                chatStore.upsertMessage(message);
                dismissAdMessage();
            };
            watch(() => route.query.from_ad, (adId) => {
                if (adId) dismissedAd.value = null;
            });
			const router = useRouter();
			const messagesHistoryContainer = ref(null);
            const virtualHistory = ref(null);
			const authStore = useAuthStore();
			const callStore = useCallStore();

			const chatStore = useChatStore();
            const inboxStore = chatStore.inboxStore;

			const chatChannel = ref(null);
			const shouldStickToBottom = ref(true);
			let resizeObserver = null;
			let activeLoadToken = 0;
			let isPreservingScroll = false;
			let pendingScrollFrame = 0;
			let scrollGeneration = 0;

			const userData = computed(() => {
                return authStore.userData;
            });

			const chatMessages = computed(() => {
                return chatStore.chatMessages;
            });

			const chatsHistory = computed(() => {
				return chatStore.inboxStore.chatsHistory;
			});

			const chatData = computed(() => {
                return chatStore.chatData;
            });

			const state = reactive({
                isLoading: true,
                fetchError: '',
                typing: BRD.createEmptyTypingState(),
				realtimeReady: false,
				forwardSource: null,
				isForwarding: false
            });
            watch(() => inboxStore.typingByChat[chatStore.chatId], value => { if (value) state.typing = value; });
			const remoteTyping = BRD.createIncomingTypingController((nextState) => {
				state.typing = nextState;
                inboxStore.typingByChat[chatStore.chatId] = nextState;
			});

			const initializeRouteChat = () => {
				let chatId = route.params.chat_id;

				if(chatId) {
					chatStore.prepareChatForRoute(chatId, {
						preferCache: true,
						primeChatData: chatStore.inboxStore.findChatById(chatId)
					});
				}
			}

			initializeRouteChat();

			const hasChatData = computed(() => {
				return hasConversationDetails(chatData.value, route.params.chat_id);
			});

			const isEditorBlocked = computed(() => {
				return Boolean(chatData.value?.chat_info?.meta?.relationship?.block?.blocking);
			});

			const canRenderEditor = computed(() => {
				return Boolean(chatStore.chatId);
			});

			const storyReturnKey = (chatId) => `zulors.messenger.story-return.${chatId}`;

			const openStory = (storyData) => {
				const chatId = route.params.chat_id || chatStore.chatId;

			if(! chatId || ! canOpenStory(storyData)) {
					return;
				}

				try {
					sessionStorage.setItem(storyReturnKey(chatId), JSON.stringify({
						scrollTop: messagesHistoryContainer.value?.scrollTop || 0,
						scrollHeight: messagesHistoryContainer.value?.scrollHeight || 0,
						savedAt: Date.now(),
					}));
				} catch(error) {
					// Story navigation must still work when session storage is unavailable.
				}

				router.push({
					name: 'stories_index',
					params: { story_uuid: storyData.story_uuid },
					query: { return_to: 'messenger_chat', chat_id: chatId },
				});
			};

			const restoreStoryReturn = (chatId) => {
				let snapshot = null;

				try {
					snapshot = JSON.parse(sessionStorage.getItem(storyReturnKey(chatId)) || 'null');
					sessionStorage.removeItem(storyReturnKey(chatId));
				} catch(error) {
					return false;
				}

				if(! snapshot || ! messagesHistoryContainer.value || (snapshot.savedAt && Date.now() - snapshot.savedAt > 10 * 60 * 1000)) {
					return false;
				}
				cancelPendingBottom();
				shouldStickToBottom.value = false;

				nextTick(() => {
					window.requestAnimationFrame(() => {
						if(messagesHistoryContainer.value) {
							messagesHistoryContainer.value.scrollTop = Math.min(
								Math.max(0, snapshot.scrollTop),
								Math.max(0, messagesHistoryContainer.value.scrollHeight - messagesHistoryContainer.value.clientHeight)
							);
							syncBottomAffinity();
						}
					});
				});

				return true;
			};

			const showDateSeparator = (messageIndex) => {
				if(messageIndex === 0) {
					return true;
				}

				return messageDateGroup(chatMessages.value[messageIndex - 1]) !== messageDateGroup(chatMessages.value[messageIndex]);
			};

			const isCompacted = (messageIndex) => {
				if(messageIndex === 0 || showDateSeparator(messageIndex)) {
					return false;
				}

				return chatMessages.value[messageIndex - 1].user_id === chatMessages.value[messageIndex].user_id;
			};

			const cancelPendingBottom = (event = null) => {
				scrollGeneration++;
				if(pendingScrollFrame) window.cancelAnimationFrame(pendingScrollFrame);
				pendingScrollFrame = 0;
				if(event?.type === 'wheel' || event?.type === 'touchstart') shouldStickToBottom.value = false;
			};

			const observeHistorySize = () => {
				if(! window.ResizeObserver || ! messagesHistoryContainer.value) {
					return false;
				}

				if(resizeObserver) {
					resizeObserver.disconnect();
				}

				resizeObserver = new ResizeObserver(() => {
					if(shouldStickToBottom.value && !isPreservingScroll) {
						scrollHistoryDown();
					}
				});

				resizeObserver.observe(messagesHistoryContainer.value);

				if(messagesHistoryContainer.value.firstElementChild) {
					resizeObserver.observe(messagesHistoryContainer.value.firstElementChild);
				}
			}

			const scrollHistoryDown = (force = false) => {
				if(!force && (!shouldStickToBottom.value || isPreservingScroll)) return;
				cancelPendingBottom();
				const generation = scrollGeneration;
				const chatId = chatStore.chatId;
				nextTick(() => {
					if(generation !== scrollGeneration || chatId !== chatStore.chatId) return;
					pendingScrollFrame = window.requestAnimationFrame(() => {
						pendingScrollFrame = 0;
						if(generation !== scrollGeneration || chatId !== chatStore.chatId || (!force && !shouldStickToBottom.value)) return;
						const container = messagesHistoryContainer.value;
						if(container) container.scrollTop = container.scrollHeight;
					});
				});
			};
			const scrollHistoryDownSettled = scrollHistoryDown;

			const getScrollSnapshot = () => {
				if(! messagesHistoryContainer.value) {
					return null;
				}
				const container = messagesHistoryContainer.value;
				const anchor = [...container.querySelectorAll('[data-chat-message-id]')].find(element => element.getBoundingClientRect().bottom > container.getBoundingClientRect().top);

				return {
					scrollTop: container.scrollTop,
					scrollHeight: container.scrollHeight,
					anchorId: anchor?.dataset.chatMessageId || null,
					anchorTop: anchor?.getBoundingClientRect().top || 0
				};
			}

			const restoreScrollSnapshot = (snapshot) => {
				if(! snapshot) {
					return false;
				}

				cancelPendingBottom();
				return nextTick(() => {
					const container = messagesHistoryContainer.value;
					if(!container) return;
					const anchor = [...container.querySelectorAll('[data-chat-message-id]')].find(element => element.dataset.chatMessageId === snapshot.anchorId);
					container.scrollTop = anchor
						? container.scrollTop + anchor.getBoundingClientRect().top - snapshot.anchorTop
						: snapshot.scrollTop + container.scrollHeight - snapshot.scrollHeight;
					syncBottomAffinity();
				});
			}

			const scrollToMessage = async (messageId) => {
                await virtualHistory.value?.scrollToMessage(messageId);
				await nextTick();
				await new Promise((resolve) => window.requestAnimationFrame(() => window.requestAnimationFrame(resolve)));

				const container = messagesHistoryContainer.value;
				const target = container && Array.from(container.querySelectorAll('[data-chat-message-id]')).find((element) => element.dataset.chatMessageId === String(messageId));

				if(! container || ! target) return false;

				cancelPendingBottom();
				shouldStickToBottom.value = false;
				const offset = target.getBoundingClientRect().top - container.getBoundingClientRect().top;
				container.scrollTo({ top: container.scrollTop + offset - (container.clientHeight - target.clientHeight) / 2, behavior: 'smooth' });
				return true;
			}
            const revealReply = async ({ messageId }) => {
                const chatId = chatStore.chatId;
                if (!chatStore.chatMessages.some(message => Number(message.id) === Number(messageId))) {
                    try { await chatStore.fetchChatMessages({ preferCache: false, aroundMessageId: messageId }); }
                    catch { toastError(__t('chat.notification_message_unavailable')); return; }
                }
                if (chatStore.chatId === chatId) await scrollToMessage(messageId);
            };

			const clearNotificationMessageQuery = () => {
				if(!route.query.message_id) return;
				const query = { ...route.query };
				delete query.message_id;
				router.replace({ name: route.name, params: route.params, query });
			}

			const isNearBottom = (threshold = 120) => {
				if(! messagesHistoryContainer.value) {
					return true;
				}

				const distanceFromBottom = messagesHistoryContainer.value.scrollHeight - messagesHistoryContainer.value.scrollTop - messagesHistoryContainer.value.clientHeight;

				return distanceFromBottom <= threshold;
			}

			const syncBottomAffinity = () => {
				shouldStickToBottom.value = isNearBottom();
			}

			const handleHistoryScroll = () => {
                requestAnimationFrame(() => chatStore.markMessagesAsRead());
				const wasNearBottom = shouldStickToBottom.value;
				syncBottomAffinity();

				if(wasNearBottom && ! shouldStickToBottom.value) cancelPendingBottom();

				if(messagesHistoryContainer.value && messagesHistoryContainer.value.scrollTop <= 96) {
					loadOlderMessages();
				}
			}

			const handleMediaSettled = () => {
				if(shouldStickToBottom.value) {
					scrollHistoryDownSettled();
				}
			}

			const loadOlderMessages = async () => {
				if(state.isLoading || isPreservingScroll || ! chatStore.chatMessagesPagination.hasMore || chatStore.chatMessagesPagination.isLoadingOlder) {
					return false;
				}

				const snapshot = getScrollSnapshot();

				isPreservingScroll = true;

				try {
					await chatStore.fetchOlderMessages();
					await restoreScrollSnapshot(snapshot);
				}
				finally {
					isPreservingScroll = false;
					syncBottomAffinity();
				}
			}

			const stopListenEventInChat = (eventName) => {
                if(chatChannel.value && window.ColibriBRD) {
                    ColibriBRD.private(chatChannel.value).stopListening(eventName);
                }
            }

            const listenEventInChat = (eventName, callback) => {
                if(chatChannel.value && window.ColibriBRD) {
                    ColibriBRD.private(chatChannel.value).listen(eventName, callback);
                }
            }

			const whisperToChat = (payload) => {
				if(chatChannel.value && window.ColibriBRD) {
					ColibriBRD.private(chatChannel.value).whisper(BRD.getEvent('CHAT_MESSAGE_TYPING'), payload);
				}
            }

			const outgoingTyping = BRD.createOutgoingTypingController((payload) => {
				chatStore.publishTyping(payload);
			});

			const detachRealtimeListeners = () => {
				if(state.realtimeReady) {
					stopListenEventInChat(BRD.getEvent('CHAT_MESSAGE_RECEIVED'));
					stopListenEventInChat(BRD.getEvent('CHAT_MESSAGE_READ'));
					stopListenEventInChat(BRD.getEvent('CHAT_MESSAGE_DELETED'));
					stopListenEventInChat(BRD.getEvent('CHAT_MESSAGE_REACTIONS_UPDATED'));
                    stopListenEventInChat(BRD.getEvent('CHAT_MEDIA_READY'));

					if(chatChannel.value && window.ColibriBRD) {
						ColibriBRD.private(chatChannel.value).stopListeningForWhisper(BRD.getEvent('CHAT_MESSAGE_TYPING'));
					}

					remoteTyping.stop();

					state.realtimeReady = false;
				}

				if(! callStore.isVisible) {
					callStore.detachRealtimeChannel();
				}
			}

			const attachRealtimeListeners = () => {
				if(! window.ColibriBRD || ! chatChannel.value) {
					return false;
				}

				if(! chatData.value?.is_group && (chatData.value?.chat_id || chatStore.chatId)) {
					callStore.attachRealtimeChannel(chatData.value?.chat_id || chatStore.chatId);
				}

				if(state.realtimeReady) {
					return true;
				}

				listenEventInChat(BRD.getEvent('CHAT_MESSAGE_RECEIVED'), function (event) {
					let messageData = event.data;
					const wasNearBottom = isNearBottom();
					const isSender = userData.value.id == messageData.user_id;

					chatStore.upsertMessage(messageData);

					if(wasNearBottom) {
						scrollHistoryDownSettled();
					}

					if(! isSender) {
						colibriSounds.activeChatMessageReceived();
						chatStore.markMessagesAsRead();
					}
				});

				listenEventInChat(BRD.getEvent('CHAT_MESSAGE_DELETED'), function (event) {
					const wasNearBottom = isNearBottom();
                    const deletedMessage = chatStore.chatMessages.find((item) => {
                        return item.id == event.data.message_id;
                    });
                    const shouldRevalidateInbox = deletedMessage?.type === 'audio'
                        && deletedMessage?.relations?.media
                        && ! Array.isArray(deletedMessage.relations.media)
                        && deletedMessage.relations.media.status === 'processing';

					chatStore.markMessageAsDeleted(event.data.message_id);

                    if(shouldRevalidateInbox) {
                        chatStore.inboxStore.scheduleUnreadStateSync(0);
                    }

					if(wasNearBottom) {
						scrollHistoryDownSettled();
					}
				});

				listenEventInChat(BRD.getEvent('CHAT_MESSAGE_REACTIONS_UPDATED'), function (event) {
					chatStore.syncMessageReactions(event.data.message_id, event.data.reactions, event.data.actor_user_id);
					chatStore.persistChatMessagesCache();
				});

                listenEventInChat(BRD.getEvent('CHAT_MEDIA_READY'), function (event) {
                    const wasNearBottom = isNearBottom();
                    chatStore.upsertMessage(event.data);

                    if(wasNearBottom) {
                        scrollHistoryDownSettled();
                    }
                });

				ColibriBRD.private(chatChannel.value).listenForWhisper(BRD.getEvent('CHAT_MESSAGE_TYPING'), remoteTyping.receive);

				listenEventInChat(BRD.getEvent('CHAT_MESSAGE_READ'), function (event) {
					chatStore.updateLastReadMessageForParticipant(event.data);
				});

				listenEventInChat(BRD.getEvent('CHAT_MESSAGE_DELIVERED'), function (event) {
					chatStore.updateLastDeliveredMessageForParticipant(event.data);
				});

				state.realtimeReady = true;
			}

			const bindRealtimeChannel = (channelId) => {
				if(! channelId) {
					return false;
				}

				const nextChannel = BRD.getChannel('CHAT', [channelId]);

				if(chatChannel.value === nextChannel && state.realtimeReady) {
					return true;
				}

				detachRealtimeListeners();
				chatChannel.value = nextChannel;
				attachRealtimeListeners();

				return true;
			}

			const handleWSStatus = (event) => {
				if(event.detail.connected) {
					detachRealtimeListeners();
					bindRealtimeChannel(chatData.value?.chat_id || chatStore.chatId || route.params.chat_id);
				}
			}

			const handleNetworkOnline = () => {
				chatStore.flushPendingTextMessages(route.params.chat_id);
			}

			const prepareChatForRoute = (chatId) => {
				state.typing = BRD.createEmptyTypingState();
				remoteTyping.stop();

				chatStore.prepareChatForRoute(chatId, {
					preferCache: true,
					primeChatData: chatStore.inboxStore.findChatById(chatId)
				});

				state.isLoading = ! (chatStore.chatMessagesLoaded && chatStore.chatMessagesChatId === chatId);
				shouldStickToBottom.value = true;
				nextTick(() => {
					observeHistorySize();
				});
				scrollHistoryDownSettled(true);
			}

			const loadChat = async (chatId) => {
				const loadToken = ++activeLoadToken;
				state.fetchError = '';

				prepareChatForRoute(chatId);
				bindRealtimeChannel(chatId);

				await nextTick();
				observeHistorySize();
				scrollHistoryDownSettled(true);

				const notificationMessageId = Number(route.query.message_id) || null;
				const [chatDataResult, messagesResult] = await Promise.allSettled([
						chatStore.fetchChatData(chatId),
						chatStore.fetchChatMessages({
							preferCache: !notificationMessageId,
							force: Boolean(notificationMessageId),
							aroundMessageId: notificationMessageId
						})
				]);

				if(loadToken !== activeLoadToken) {
					return false;
				}

				if(chatDataResult.status === 'rejected' && ! hasChatData.value) {
					state.fetchError = chatDataResult.reason?.message || 'Unable to open this conversation.';
				}
				if(messagesResult.status === 'rejected' && !chatMessages.value.length) state.fetchError = messagesResult.reason?.message || 'Unable to load messages.';

				if (chatMessages.value.length > 0) {
					chatStore.markMessagesAsRead();
				}

				state.isLoading = false;

				bindRealtimeChannel(chatData.value?.chat_id || chatId);
				observeHistorySize();
				chatStore.flushPendingTextMessages(chatId).catch(() => {});
                chatStore.syncChatChanges().catch(() => {});
				if(notificationMessageId) {
					const foundTarget = messagesResult.status === 'fulfilled' && await scrollToMessage(notificationMessageId);

					if(foundTarget) {
						clearNotificationMessageQuery();
					}
					else {
						toastError(__t('chat.notification_message_unavailable'));
						clearNotificationMessageQuery();
						scrollHistoryDownSettled(true);
					}
				}
				else if(! restoreStoryReturn(chatId)) {
					scrollHistoryDownSettled(true);
				}
			}

			const refreshActiveChat = async () => {
				const chatId = route.params.chat_id;

				if(!chatId || chatStore.chatId !== chatId || state.isLoading || document.hidden) {
					return false;
				}

				const loadToken = activeLoadToken;
				const wasNearBottom = isNearBottom();
				const snapshot = wasNearBottom || isPreservingScroll ? null : getScrollSnapshot();

				await Promise.allSettled([
					chatStore.fetchChatData(chatId),
					chatStore.fetchChatMessages({ force: true })
				]);

				if(loadToken !== activeLoadToken || route.params.chat_id !== chatId) return false;

				if(chatMessages.value.length > 0) {
					chatStore.markMessagesAsRead();
				}

				bindRealtimeChannel(chatData.value?.chat_id || chatId);
				observeHistorySize();
				if(snapshot) await restoreScrollSnapshot(snapshot);

				if(wasNearBottom) {
					scrollHistoryDownSettled();
				}
			}

			useInstantRevalidation(refreshActiveChat, {
				routeKey: () => {
					return route.params.chat_id;
				},
				interval: 60000,
				minDelay: 1500
			});

			const scrollToViewerReply = (chatId) => {
			    if (String(chatId) === String(chatStore.chatId)) scrollHistoryDownSettled(true);
			};

			onMounted(async function() {
			    colibriEventBus.on('messenger-history:reveal', revealReply);
                colibriEventBus.on('messenger-message:scroll-to-reply', scrollToViewerReply);
				window.addEventListener('colibri:ws-status', handleWSStatus);
				window.addEventListener('online', handleNetworkOnline);
				await loadChat(route.params.chat_id);
			});

			onUnmounted(() => {
			    colibriEventBus.off('messenger-history:reveal', revealReply);
                colibriEventBus.off('messenger-message:scroll-to-reply', scrollToViewerReply);
				window.removeEventListener('colibri:ws-status', handleWSStatus);
				window.removeEventListener('online', handleNetworkOnline);
				++activeLoadToken;
				outgoingTyping.stop(null, { silent: true });
				remoteTyping.stop();
                detachRealtimeListeners();
				cancelPendingBottom();

				if(resizeObserver) {
					resizeObserver.disconnect();
				}
            });

			watch(() => {
				return route.params.chat_id;
			}, (chatId) => {
				if(chatId) {
					loadChat(chatId);
				}
			});

			watch(() => route.query.message_id, (messageId, previousMessageId) => {
				if(messageId && messageId !== previousMessageId && route.params.chat_id) {
					loadChat(route.params.chat_id);
				}
			});

			watch(() => {
				return chatMessages.value.length;
			}, (messagesCount, oldMessagesCount) => {
				if(! messagesCount || messagesCount === oldMessagesCount || isPreservingScroll) {
					return;
				}

				nextTick(() => {
					observeHistorySize();
				});

				const latestMessage = chatMessages.value.at(-1);
                nextTick(() => requestAnimationFrame(() => chatStore.markMessagesAsRead()));

				if(shouldStickToBottom.value) {
					scrollHistoryDownSettled();
				}
			});

			watch(() => {
				return state.typing.is_typing;
			}, () => {
				if(shouldStickToBottom.value) {
					scrollHistoryDownSettled();
				}
			});

			return {
                historyChatId: computed(() => chatStore.chatId),
                firstUnreadId: computed(() => chatMessages.value.find(message => Number(message.id) > Number(chatData.value.meta?.read_cursor || 0) && Number(message.user_id) !== Number(userData.value.id))?.id),
                hasMoreNewer: computed(() => Boolean(chatStore.chatMessagesPagination.hasMoreNewer)),
                chatStore,
                jumpToLatest: async () => {
                    await chatStore.fetchChatMessages({ force: true, preferCache: false, replace: true });
                    chatStore.chatMessagesPagination.hasMoreNewer = false;
                    shouldStickToBottom.value = true;
                    virtualHistory.value?.refresh();
                    scrollHistoryDown('auto', true);
                },
                virtualHistory, shouldStickToBottom,
				chatMessages: chatMessages,
				chatsHistory: chatsHistory,
				state: state,
				chatData: chatData,
				hasChatData: hasChatData,
				isEditorBlocked: isEditorBlocked,
				canRenderEditor: canRenderEditor,
				adMessageEntry, dismissAdMessage, receiveAdMessage,
                retryChat: () => loadChat(route.params.chat_id),
				openStory: openStory,
				showDateSeparator: showDateSeparator,
				isCompacted: isCompacted,
				messagesHistoryContainer: messagesHistoryContainer,
				scrollHistoryDownSettled: scrollHistoryDownSettled,
				handleHistoryScroll: handleHistoryScroll,
				cancelPendingBottom: cancelPendingBottom,
				handleMediaSettled: handleMediaSettled,
				isTyping: computed(() => {
                    return state.typing.is_typing;
                }),
				handleMessageDelete: (messageData) => {
					const modalData = {
						title: __t('prompt.delete_message.title'),
                        description: (messageData.isSender ? __t('prompt.delete_message.description') : __t('prompt.delete_message_for_me.description')),
                        confirmButtonText: (messageData.isSender ? null : __t('prompt.delete_message_for_me.confirm')),
                        onConfirm: async () => {
                            await chatStore.deleteMessage(messageData.messageId);
                        }
					};

					if(messageData.isSender) {
						modalData.confirmSecondary = true;
						modalData.confirmSecondaryText = __t('chat.delete_message_for_all');
						modalData.onConfirmSecondary = async () => {
							await chatStore.deleteMessage(messageData.messageId, true);
						}
					}

                    colibriEventBus.emit('confirmation-modal:open', modalData);
                },
				handleMessageCopy: (messageData) => {
					try {
						navigator.clipboard.writeText(messageData.content).then(() => {
							toastSuccess(__t('toast.chat.message_text_copied'), 1000);
						});
					} catch (error) {
						toastError(error);
					}
				},
				handleMessageForward: (messageData) => {
					if(! Number.isFinite(Number(messageData?.id)) || messageData?.meta?.local_outgoing?.pending) {
						return;
					}

					chatStore.inboxStore.hydrateChatsHistoryCache();
					state.forwardSource = messageData;
					chatStore.inboxStore.fetchChatsHistory().catch(() => {});
				},
				forwardToChat: async (destinationChatId) => {
					if(state.isForwarding || ! state.forwardSource) {
						return;
					}

					state.isForwarding = true;

					try {
						await chatStore.forwardMessage(state.forwardSource, destinationChatId);
						state.forwardSource = null;
						toastSuccess(__t('chat.message_forwarded'), 1000);
					} catch(error) {
						toastError(error?.message || __t('chat.forwarding_failed'));
					} finally {
						state.isForwarding = false;
					}
				},
				handleMessageTyping: () => {
                    if(window.ColibriBRConnected) {
                        outgoingTyping.bump({
							name: userData.value.name,
							avatar_url: userData.value.avatar_url
						});
                    }
                }
			};
		},
		components: {
            VirtualChatHistory,
            AdMessageComposer,
			ChatMessage: ChatMessage,
			ChatDateSeparator: ChatDateSeparator,
			ChatHeader: ChatHeader,
			ChatMessageTyping: ChatMessageTyping,
			ChatEditor: ChatEditor,
            Soundbar: Soundbar,
            ChatEditorLock: ChatEditorLock,
			ForwardMessageDialog: ForwardMessageDialog,
		}
	});
</script>
