<template>
    <div class="relative">
        <div class="flex h-screen">
            <div class="flex flex-1 min-h-0 h-full flex-col overflow-hidden">
                <div class="border-b border-bord-card shrink-0">
                    <ChatHeader v-if="hasChatData" v-on:open-story="openStory" v-bind:typingUser="state.typing"></ChatHeader>
                    <div v-else class="h-16"></div>
                </div>
                <div
                    ref="chatContainerBlock"
                    class="flex-1 min-h-0 overflow-x-hidden overflow-y-auto"
                    v-on:scroll.passive="handleHistoryScroll"
                    v-on:wheel.passive="cancelPendingBottom"
                    v-on:touchstart.passive="cancelPendingBottom"
                    v-on:load.capture="handleMediaSettled"
                    v-on:loadedmetadata.capture="handleMediaSettled"
                    v-on:canplay.capture="handleMediaSettled">
                    <div class="flex min-h-full flex-col py-4">
                        <div v-if="hasChatData" class="shrink-0 border-b border-bord-card py-8">
                            <ChatOverview></ChatOverview>
                        </div>
                        <div class="mt-auto pb-4 pt-2">
                            <div>
                                <template v-if="chatMessages.length">
                                    <VirtualChatHistory :key="historyChatId" ref="virtualHistory" :messages="chatMessages" :scroll-container="chatContainerBlock" v-slot="{ message: messageData, index: messageIndex }">
                                        <div v-if="messageData.id === firstUnreadId" class="my-3 border-y border-bord-pr py-2 text-center text-xs text-brand-900" role="status">{{ $t('chat.unread_messages') }}</div>
                                        <ChatDateSeparator
                                            v-if="showDateSeparator(messageIndex)"
                                            v-bind:dateValue="messageData.date.iso"
                                        ></ChatDateSeparator>

                                        <ChatMessage
                                            v-on:delete="handleMessageDelete"
                                            v-on:reply="handleMessageReply"
                                            v-on:copy="handleMessageCopy"
                                            v-on:forward="handleMessageForward"
                                            v-bind:isCompacted="isCompacted(messageIndex)"
                                        v-bind:messageData="messageData"></ChatMessage>
                                    </VirtualChatHistory>
                                </template>
                                <template v-else-if="state.isLoading">
                                    <div class="py-12 text-center">
                                        <p class="text-par-s text-lab-sc">
                                            {{ $t('labels.loading') }}...
                                        </p>
                                    </div>
                                </template>
                                <template v-else-if="state.fetchError">
                                    <div class="py-12 text-center" role="alert">
                                        <p class="text-par-s text-lab-sc">{{ state.fetchError }}</p>
                                        <button type="button" class="mt-3 underline text-par-s text-brand-900" @click="retryChat">Try again</button>
                                    </div>
                                </template>
                                <template v-else>
                                    <div class="py-12 text-center">
                                        <p class="text-par-s text-lab-sc">
                                            {{  $t('chat.no_messages_found') }}
                                        </p>
                                    </div>
                                </template>

                                <ChatMessageTyping v-if="isTyping" v-bind:typingUser="state.typing"></ChatMessageTyping>
                            </div>
                        </div>
                    </div>
                </div>
                <button v-if="!shouldStickToBottom || hasMoreNewer" type="button" class="absolute right-4 bottom-24 z-30 rounded-full border border-bord-pr bg-bg-pr px-4 py-3 text-par-s text-lab-pr shadow-lg" @click="jumpToLatest">{{ $t('chat.jump_latest') }} ↓</button>
                <div class="shrink-0">
                    <template v-if="! isGroup && chatData.chat_info?.meta?.relationship?.block?.blocking">
                        <ChatFormLock></ChatFormLock>
                    </template>
                    <AdMessageComposer v-else-if="adMessageEntry" :key="adMessageEntry.adId" :entry="adMessageEntry"
                        :max-length="Number(chatData.validation_rules?.content?.max) || 2000"
                        @dismiss="dismissAdMessage" @sent="receiveAdMessage" />
                    <template v-else>
                        <ChatForm v-on:typing="handleMessageTyping"></ChatForm>
                    </template>
                </div>
            </div>

        </div>
    </div>
    <ForwardMessageDialog
        v-bind:isOpen="Boolean(state.forwardSource)"
        v-bind:chats="inboxStore.chatsHistory"
        v-bind:sourceMessage="state.forwardSource"
        v-bind:isSubmitting="state.isForwarding"
        v-on:close="state.forwardSource = null"
        v-on:confirm="forwardToChat"></ForwardMessageDialog>
</template>

<script>
import VirtualChatHistory from '@/kernel/vue/components/chat/VirtualChatHistory.vue';
    import { defineComponent, ref, nextTick, onMounted, reactive, computed, onUnmounted, watch } from 'vue';
    import { colibriSounds } from '@/kernel/services/sounds/index.js';
    import AdMessageComposer from '@/kernel/vue/components/ads/AdMessageComposer.vue';
    import { getAdMessageEntry } from '@/kernel/services/ads/messenger.js';
    import { useRoute, useRouter } from 'vue-router';
    import { useChatStore } from '@D/store/chats/chat.store.js';
    import { useInboxStore } from '@D/store/chats/inbox.store.js';
    import { useAuthStore } from '@D/store/auth/auth.store.js';
    import { useCallStore } from '@D/store/calls/call.store.js';
    import { colibriEventBus } from '@/kernel/events/bus/index.js';
    import { useInstantRevalidation } from '@/kernel/vue/composables/instant-revalidation/index.js';

    import ChatHeader from '@D/views/messenger/children/chat/parts/ChatHeader.vue';
    import ChatOverview from '@D/views/messenger/children/chat/parts/ChatOverview.vue';
    import ChatMessage from '@D/views/messenger/children/chat/parts/ChatMessage.vue';
    import ChatMessageTyping from '@D/views/messenger/children/chat/parts/ChatMessageTyping.vue';
    import ChatForm from '@D/views/messenger/children/chat/parts/ChatForm.vue';
    import ChatFormLock from '@D/views/messenger/children/chat/parts/ChatFormLock.vue';
    import ForwardMessageDialog from '@/kernel/vue/components/chat/ForwardMessageDialog.vue';
    import ChatDateSeparator from '@/kernel/vue/components/chat/ChatDateSeparator.vue';
    import { hasMessageDateSeparator, isMessageCompacted } from '@/kernel/helpers/chat/message-presentation.js';
    import { hasConversationDetails } from '@/kernel/helpers/chat/chat-data-readiness.js';
    import { canOpenStory } from '@/kernel/helpers/story/can-open-story.js';

    import BRD from '@/kernel/websockets/brd/index.js';

    export default defineComponent({
        setup: function() {
            const state = reactive({
                isLoading: true,
                fetchError: '',
                typing: BRD.createEmptyTypingState(),
                realtimeReady: false,
                forwardSource: null,
                isForwarding: false
            });

            const authStore = useAuthStore();
            const chatStore = useChatStore();
            const inboxStore = useInboxStore();
            watch(() => inboxStore.typingByChat[chatStore.chatId], value => { if (value) state.typing = value; });

            const callStore = useCallStore();
            const router = useRouter();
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

            const chatContainerBlock = ref(null);
            const virtualHistory = ref(null);
            const shouldStickToBottom = ref(true);
            let activeLoadToken = 0;
            let activeRealtimeChannel = null;
            let isPreservingScroll = false;
            let pendingScrollFrame = 0;
            let scrollGeneration = 0;
            let resizeObserver = null;

            const userData = computed(() => {
                return authStore.userData || {};
            });

            const chatData = computed(() => {
                return chatStore.chatData || {};
            });

            const hasChatData = computed(() => {
                return hasConversationDetails(chatData.value, route.params.chat_id);
            });

            const isGroup = computed(() => {
                return Boolean(chatData.value?.is_group);
            });

            const chatMessages = computed(() => {
                return chatStore.chatMessages;
            });

            const storyReturnKey = (chatId) => `zulors.messenger.story-return.${chatId}`;

            const openStory = (storyData) => {
                const chatId = route.params.chat_id || chatStore.chatId;

                if(! chatId || ! canOpenStory(storyData)) {
                    return;
                }

                try {
                    sessionStorage.setItem(storyReturnKey(chatId), JSON.stringify({
                        scrollTop: chatContainerBlock.value?.scrollTop || 0,
                        scrollHeight: chatContainerBlock.value?.scrollHeight || 0,
                        savedAt: Date.now(),
                    }));
                } catch(error) {
                    // Story navigation should still work when session storage is unavailable.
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

                if(! snapshot || ! chatContainerBlock.value || (snapshot.savedAt && Date.now() - snapshot.savedAt > 10 * 60 * 1000)) {
                    return false;
                }

                cancelPendingBottom();
                shouldStickToBottom.value = false;

                nextTick(() => {
                    window.requestAnimationFrame(() => {
                        if(chatContainerBlock.value) {
                            chatContainerBlock.value.scrollTop = Math.min(
                                Math.max(0, snapshot.scrollTop),
                                Math.max(0, chatContainerBlock.value.scrollHeight - chatContainerBlock.value.clientHeight)
                            );
                            syncBottomAffinity();
                        }
                    });
                });

                return true;
            };

            const remoteTyping = BRD.createIncomingTypingController((nextState) => {
                state.typing = nextState;
                inboxStore.typingByChat[chatStore.chatId] = nextState;
            });

            const getScrollSnapshot = () => {
                if(! chatContainerBlock.value) {
                    return null;
                }

                const container = chatContainerBlock.value;
                const anchor = [...container.querySelectorAll('[data-chat-message-id]')].find(element => element.getBoundingClientRect().bottom > container.getBoundingClientRect().top);

                return {
                    scrollTop: container.scrollTop,
                    scrollHeight: container.scrollHeight,
                    anchorId: anchor?.dataset.chatMessageId || null,
                    anchorTop: anchor?.getBoundingClientRect().top || 0
                };
            };

            const restoreScrollSnapshot = (snapshot) => {
                if(! snapshot) {
                    return false;
                }

                cancelPendingBottom();
                return nextTick(() => {
                    const container = chatContainerBlock.value;
                    if(!container) return;
                    const anchor = [...container.querySelectorAll('[data-chat-message-id]')].find(element => element.dataset.chatMessageId === snapshot.anchorId);
                    container.scrollTop = anchor
                        ? container.scrollTop + anchor.getBoundingClientRect().top - snapshot.anchorTop
                        : snapshot.scrollTop + container.scrollHeight - snapshot.scrollHeight;
                    syncBottomAffinity();
                });
            };

            const isNearBottom = (threshold = 120) => {
                if(! chatContainerBlock.value) {
                    return true;
                }

                return (chatContainerBlock.value.scrollHeight - chatContainerBlock.value.scrollTop - chatContainerBlock.value.clientHeight) <= threshold;
            };

            const syncBottomAffinity = () => {
                shouldStickToBottom.value = isNearBottom();
            };

            const cancelPendingBottom = (event = null) => {
                scrollGeneration++;
                if(pendingScrollFrame) window.cancelAnimationFrame(pendingScrollFrame);
                pendingScrollFrame = 0;
                if(event?.type === 'wheel' || event?.type === 'touchstart') shouldStickToBottom.value = false;
            };

            const scrollHistoryDown = (behavior = 'auto', force = false) => {
                if(!force && (!shouldStickToBottom.value || isPreservingScroll)) return;
                cancelPendingBottom();
                const generation = scrollGeneration;
                const chatId = chatStore.chatId;
                nextTick(() => {
                    if(generation !== scrollGeneration || chatId !== chatStore.chatId) return;
                    pendingScrollFrame = window.requestAnimationFrame(() => {
                        pendingScrollFrame = 0;
                        if(generation !== scrollGeneration || chatId !== chatStore.chatId || (!force && !shouldStickToBottom.value)) return;
                        chatContainerBlock.value?.scrollTo({ top: chatContainerBlock.value.scrollHeight, behavior });
                    });
                });
            };

            const scrollToMessage = async (messageId) => {
                await virtualHistory.value?.scrollToMessage(messageId);
                await nextTick();
                await new Promise((resolve) => window.requestAnimationFrame(() => window.requestAnimationFrame(resolve)));

                const container = chatContainerBlock.value;
                const target = container && Array.from(container.querySelectorAll('[data-chat-message-id]')).find((element) => element.dataset.chatMessageId === String(messageId));

                if(! container || ! target) return false;

                cancelPendingBottom();
                shouldStickToBottom.value = false;
                const offset = target.getBoundingClientRect().top - container.getBoundingClientRect().top;
                container.scrollTo({ top: container.scrollTop + offset - (container.clientHeight - target.clientHeight) / 2, behavior: 'smooth' });
                return true;
            };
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
            };

            const observeHistorySize = () => {
                resizeObserver?.disconnect();
                if(!window.ResizeObserver || !chatContainerBlock.value) return;
                resizeObserver = new ResizeObserver(() => {
                    if(shouldStickToBottom.value && !isPreservingScroll) scrollHistoryDown();
                });
                resizeObserver.observe(chatContainerBlock.value.firstElementChild || chatContainerBlock.value);
            };

            const handleMediaSettled = () => {
                if(shouldStickToBottom.value) {
                    scrollHistoryDown();
                }
            };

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
            };

            const handleHistoryScroll = () => {
                requestAnimationFrame(() => chatStore.markMessagesAsRead());
                const wasNearBottom = shouldStickToBottom.value;
                syncBottomAffinity();

                if(wasNearBottom && ! shouldStickToBottom.value) cancelPendingBottom();

                if(chatContainerBlock.value && chatContainerBlock.value.scrollTop <= 96) {
                    loadOlderMessages();
                }
            };

            const stopListenEventInChat = (eventName) => {
                if(activeRealtimeChannel && window.ColibriBRD) {
                    ColibriBRD.private(activeRealtimeChannel).stopListening(eventName);
                }
            };

            const listenEventInChat = (eventName, callback) => {
                if(activeRealtimeChannel && window.ColibriBRD) {
                    ColibriBRD.private(activeRealtimeChannel).listen(eventName, callback);
                }
            };

            const stopListeningForWhisperInChat = (whisperEvent) => {
                if(activeRealtimeChannel && window.ColibriBRD) {
                    ColibriBRD.private(activeRealtimeChannel).stopListeningForWhisper(whisperEvent);
                }
            };

            const listenWhisperInChat = (whisperEvent, callback) => {
                if(activeRealtimeChannel && window.ColibriBRD) {
                    ColibriBRD.private(activeRealtimeChannel).listenForWhisper(whisperEvent, callback);
                }
            };

            const whisperToChat = (whisperEvent, eventData) => {
                if(activeRealtimeChannel && window.ColibriBRD) {
                    ColibriBRD.private(activeRealtimeChannel).whisper(whisperEvent, eventData);
                }
            };

            const detachRealtimeListeners = () => {
                if(state.realtimeReady) {
                    stopListenEventInChat(BRD.getEvent('CHAT_MESSAGE_RECEIVED'));
                    stopListenEventInChat(BRD.getEvent('CHAT_MESSAGE_READ'));
                    stopListenEventInChat(BRD.getEvent('CHAT_MESSAGE_DELIVERED'));
                    stopListenEventInChat(BRD.getEvent('CHAT_MESSAGE_DELETED'));
                    stopListenEventInChat(BRD.getEvent('CHAT_MESSAGE_REACTIONS_UPDATED'));
                    stopListenEventInChat(BRD.getEvent('CHAT_MEDIA_READY'));
                    stopListeningForWhisperInChat(BRD.getEvent('CHAT_MESSAGE_TYPING'));
                    remoteTyping.stop();

                    state.realtimeReady = false;
                }

                if(! callStore.isVisible) {
                    callStore.detachRealtimeChannel();
                }
            };

            const attachRealtimeListeners = () => {
                if(! window.ColibriBRD || ! activeRealtimeChannel) {
                    return false;
                }

                if(! chatData.value?.is_group && (chatData.value?.chat_id || chatStore.chatId)) {
                    callStore.attachRealtimeChannel(chatData.value?.chat_id || chatStore.chatId);
                }

                if(state.realtimeReady) {
                    return true;
                }

                listenEventInChat(BRD.getEvent('CHAT_MESSAGE_RECEIVED'), function (event) {
                    const messageData = event.data;

                    if(messageData?.chat_uuid && messageData.chat_uuid !== chatStore.chatId) {
                        chatStore.upsertMessage(messageData);

                        return;
                    }

                    const wasNearBottom = isNearBottom();
                    const isSender = (userData.value.id == messageData.user_id);

                    chatStore.upsertMessage(messageData);

                    if(wasNearBottom) {
                        scrollHistoryDown(isSender ? 'smooth' : 'auto');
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
                        scrollHistoryDown();
                    }
                });

                listenEventInChat(BRD.getEvent('CHAT_MESSAGE_REACTIONS_UPDATED'), function (event) {
                    chatStore.syncMessageReactions(event.data.message_id, event.data.reactions, event.data.actor_user_id);
                });

                listenEventInChat(BRD.getEvent('CHAT_MEDIA_READY'), function (event) {
                    const wasNearBottom = isNearBottom();

                    chatStore.upsertMessage(event.data);

                    if(wasNearBottom) {
                        scrollHistoryDown();
                    }
                });

                listenWhisperInChat(BRD.getEvent('CHAT_MESSAGE_TYPING'), remoteTyping.receive);

                listenEventInChat(BRD.getEvent('CHAT_MESSAGE_READ'), function (event) {
                    chatStore.updateLastReadMessageForParticipant(event.data);
                });

                listenEventInChat(BRD.getEvent('CHAT_MESSAGE_DELIVERED'), function (event) {
                    chatStore.updateLastDeliveredMessageForParticipant(event.data);
                });

                state.realtimeReady = true;
            };

            const bindRealtimeChannel = (chatId) => {
                if(! chatId) {
                    return false;
                }

                const nextChannel = BRD.getChannel('CHAT', [chatId]);

                if(activeRealtimeChannel === nextChannel && state.realtimeReady) {
                    return true;
                }

                detachRealtimeListeners();
                activeRealtimeChannel = nextChannel;
                attachRealtimeListeners();

                return true;
            };

            const refreshActiveChat = async () => {
                const chatId = route.params.chat_id;

                if(! chatId || chatStore.chatId !== chatId) {
                    return false;
                }

                const loadToken = activeLoadToken;
                const wasNearBottom = isNearBottom();
                const snapshot = getScrollSnapshot();

                await Promise.allSettled([
                    chatStore.fetchChatData(chatId, { preferCache: false }),
                    chatStore.fetchChatMessages({ force: true, preferCache: false })
                ]);

                if(loadToken !== activeLoadToken || route.params.chat_id !== chatId) {
                    return false;
                }

                if(chatMessages.value.length > 0) {
                    chatStore.markMessagesAsRead();
                }

                state.isLoading = false;
                bindRealtimeChannel(chatData.value?.chat_id || chatId);

                if(!wasNearBottom && !isPreservingScroll) await restoreScrollSnapshot(snapshot);
                if(wasNearBottom) {
                    scrollHistoryDown();
                }
            };

            const handleWSStatus = (event) => {
                if(event?.detail?.connected) {
                    bindRealtimeChannel(chatData.value?.chat_id || chatStore.chatId || route.params.chat_id);
                    refreshActiveChat();
                }
            };

            const handleNetworkOnline = () => {
                chatStore.flushPendingTextMessages(route.params.chat_id);
            };

            const loadChat = async (chatId) => {
                if(! chatId) {
                    return false;
                }

                const loadToken = ++activeLoadToken;
                state.fetchError = '';
                const inboxChatData = chatStore.inboxStore.findChatById(chatId);

                state.typing = BRD.createEmptyTypingState();
                remoteTyping.stop();
                shouldStickToBottom.value = true;

                chatStore.prepareChatForRoute(chatId, {
                    preferCache: true,
                    primeChatData: inboxChatData
                });

                state.isLoading = ! (chatStore.chatMessagesLoaded && chatStore.chatMessagesChatId === chatId);
                bindRealtimeChannel(chatId);

                await nextTick();

                observeHistorySize();
                if(chatMessages.value.length) scrollHistoryDown('auto', true);

                const notificationMessageId = Number(route.query.message_id) || null;
                const [chatDataResult, messagesResult] = await Promise.allSettled([
                    chatStore.fetchChatData(chatId, { preferCache: true }),
                    chatStore.fetchChatMessages({
                        preferCache: !notificationMessageId,
                        force: Boolean(notificationMessageId),
                        aroundMessageId: notificationMessageId
                    })
                ]);

                if(loadToken !== activeLoadToken || route.params.chat_id !== chatId) {
                    return false;
                }

                if(chatDataResult.status === 'rejected' && ! hasChatData.value) {
                    state.fetchError = chatDataResult.reason?.message || 'Unable to open this conversation.';
                }
                if(messagesResult.status === 'rejected' && !chatMessages.value.length) state.fetchError = messagesResult.reason?.message || 'Unable to load messages.';

                if(chatMessages.value.length > 0) {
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
                        scrollHistoryDown('auto', true);
                    }
                }
                else if(! restoreStoryReturn(chatId)) {
                    scrollHistoryDown('auto', true);
                }
            };

            useInstantRevalidation(refreshActiveChat, {
                routeKey: () => {
                    return route.params.chat_id;
                },
				interval: 60000,
                minDelay: 1500
            });

            const outgoingTyping = BRD.createOutgoingTypingController((payload) => {
                chatStore.publishTyping(payload);
            });

            const scrollToViewerReply = (chatId) => {
                if (String(chatId) === String(chatStore.chatId)) scrollHistoryDown('auto', true);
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
                outgoingTyping.stop(null, { silent: true });
                remoteTyping.stop();
                detachRealtimeListeners();
                cancelPendingBottom();
                resizeObserver?.disconnect();
            });

            watch(() => {
                return route.params.chat_id;
            }, (chatId, previousChatId) => {
                if(chatId && chatId !== previousChatId) {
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

                const latestMessage = chatMessages.value[messagesCount - 1];
                nextTick(() => requestAnimationFrame(() => chatStore.markMessagesAsRead()));
                const isSender = latestMessage && userData.value.id == latestMessage.user_id;

                if(shouldStickToBottom.value) {
                    scrollHistoryDown(isSender ? 'smooth' : 'auto');
                }
            });

            watch(() => {
                return state.typing.is_typing;
            }, () => {
                if(shouldStickToBottom.value) {
                    scrollHistoryDown();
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
                state: state,
                adMessageEntry, dismissAdMessage, receiveAdMessage,
                retryChat: () => loadChat(route.params.chat_id),
                openStory: openStory,
                chatData: chatData,
                hasChatData: hasChatData,
                chatMessages: chatMessages,
                isGroup: isGroup,
                chatContainerBlock: chatContainerBlock,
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

                            toastSuccess(__t('toast.chat.message_deleted'), 1000);
                        },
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
                handleMessageReply: (messageData) => {
                    colibriEventBus.emit('messenger-message:reply', {
                        messageData: messageData
                    });
                },
                handleMessageCopy: (messageData) => {
                    navigator.clipboard.writeText(messageData.content).then(() => {
                        toastSuccess(__t('toast.chat.message_text_copied'), 1000);
                    });
                },
                inboxStore: inboxStore,
                handleMessageForward: (messageData) => {
                    if(! Number.isFinite(Number(messageData?.id)) || messageData?.meta?.local_outgoing?.pending) {
                        return;
                    }

                    inboxStore.hydrateChatsHistoryCache();
                    state.forwardSource = messageData;
                    inboxStore.fetchChatsHistory().catch(() => {});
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
                        alert(error?.message || __t('chat.forwarding_failed'));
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
                },
                showDateSeparator: (messageIndex) => {
                    return hasMessageDateSeparator(chatMessages.value, messageIndex);
                },
                isCompacted: (messageIndex) => {
                    return isMessageCompacted(chatMessages.value, messageIndex);
                }
            }
        },
        components: {
            VirtualChatHistory,
            AdMessageComposer,
            ChatHeader: ChatHeader,
            ChatOverview: ChatOverview,
            ChatMessage: ChatMessage,
            ChatDateSeparator: ChatDateSeparator,
            ChatMessageTyping: ChatMessageTyping,
            ChatForm: ChatForm,
            ChatFormLock: ChatFormLock,
            ForwardMessageDialog: ForwardMessageDialog,
        }
    });
</script>
