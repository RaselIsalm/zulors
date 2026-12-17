import { defineStore } from 'pinia';
import { AxiosAuth } from '@/kernel/services/axios/index.js';
import { directVideoUpload } from '@/kernel/services/media/r2-direct-video-upload.js';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
import {
    buildPendingAudioLocalState,
    createPendingAudioMessage,
    mergeIncomingAudioMessage,
    withLocalAudioState,
} from '@/kernel/helpers/chat/pending-audio-message.js';
import { useInboxStore } from '@D/store/chats/inbox.store.js';
import { useAuthStore } from '@D/store/auth/auth.store.js';
import {
	buildReplySnapshot,
	createOptimisticOutgoingMessage,
	createOptimisticMediaMessage,
} from '@/kernel/helpers/chat/pending-outgoing-message.js';
import { readMessengerCache, removeMessengerCache, writeMessengerCache } from '@/kernel/services/cache/messenger-cache.js';
import { createChatClientUid } from '@/kernel/helpers/chat/client-uid.js';
import { pendingTextMessagesForChat, queuePendingTextMessage, removePendingTextMessage } from '@/kernel/services/chat/text-outbox.js';
import { hasConversationDetails } from '@/kernel/helpers/chat/chat-data-readiness.js';
import { findMatchingMessageIndex, inheritMessageOrder, isLocalMessage, mergeMessageLists, messageClientUid, movePendingMediaToEnd, revokeOptimisticMedia } from '@/kernel/helpers/chat/message-identity.js';

const CHAT_CACHE_TTL = 1000 * 60 * 60 * 24;
const MESSAGE_PAGE_SIZE = 30;
const messengerPrefetchRequests = new Map();

function viewerChatCacheScope() {
	const viewerId = useAuthStore().userData?.id;

	return viewerId ? `viewer-${viewerId}:chat` : null;
}

function isTemporaryMessageSendError(error) {
	const status = Number(error?.response?.status || 0);
	return !status || status === 408 || status === 429 || status >= 500;
}

function createMessagesPagination() {
	return {
		hasMore: false,
		nextBeforeId: null,
		isLoadingOlder: false
	};
}

function normalizeMessagesCachePayload(payload = {}) {
	if(Array.isArray(payload)) {
		return {
			messages: payload,
			pagination: createMessagesPagination()
		};
	}

	return {
		messages: Array.isArray(payload?.messages) ? payload.messages : [],
		pagination: {
			...createMessagesPagination(),
			...(payload?.pagination || {})
		}
	};
}

const useChatStore = defineStore('chats_chat', {
	state: () => {
		return {
			cacheViewerId: useAuthStore().userData?.id ? String(useAuthStore().userData.id) : null,
			chatId: null,
			chatData: {},
			chatDataChatId: null,
			chatMessages: [],
			chatMessagesChatId: null,
			chatMessagesLoaded: false,
			chatMessagesFetchedAt: 0,
			chatMessagesPagination: createMessagesPagination(),
			chatParticipants: [],
			chatParticipantsChatId: null,
			chatDataRequestToken: 0,
			chatMessagesRequestToken: 0,
			chatOlderMessagesRequestToken: 0,
			chatParticipantsRequestToken: 0,
			inboxStore: useInboxStore(),
            messageForm: {
                videoRecorder: {
                    elapsed: 0,
                }
            }
		};
	},
	getters: {
		isDirect: function() {
			return this.chatData.type == 'direct';
		},
		hasDescription: function() {
            if(! this.chatData.chat_info?.description) {
                return false;
            }
            else {
                return this.chatData.chat_info.description.length > 0;
            }
		},
		otherParticipants: function() {
			return this.chatData.relations?.participants || [];
		}
	},
	actions: {
		ensureViewerScope: function() {
			const viewerId = useAuthStore().userData?.id ? String(useAuthStore().userData.id) : null;

			if(this.cacheViewerId !== viewerId) {
				this.chatMessages.forEach(revokeOptimisticMedia);
				this.$reset();
			}
		},
		resetForViewer: function() {
			this.chatMessages.forEach(revokeOptimisticMedia);
			this.$reset();
		},
		resetChatState: function(chatId = null) {
			this.ensureViewerScope();
			this.chatMessages.forEach(revokeOptimisticMedia);
			this.chatId = chatId;
			this.chatData = {};
			this.chatDataChatId = null;
			this.chatMessages = [];
			this.chatMessagesChatId = chatId;
			this.chatMessagesLoaded = false;
			this.chatMessagesFetchedAt = 0;
			this.chatMessagesPagination = createMessagesPagination();
			this.chatParticipants = [];
			this.chatParticipantsChatId = null;
		},
		clearChatCache: function(chatId = this.chatId) {
			const cacheScope = viewerChatCacheScope();

			if(! chatId || !cacheScope) {
				return false;
			}

			removeMessengerCache(cacheScope, `${chatId}:data`);
			removeMessengerCache(cacheScope, `${chatId}:messages`);
			removeMessengerCache(cacheScope, `${chatId}:participants`);

			return true;
		},
		clearChatSlicesForTarget: function(chatId) {
			if(this.chatDataChatId !== chatId) {
				this.chatData = {};
				this.chatDataChatId = null;
				this.chatParticipants = [];
				this.chatParticipantsChatId = null;
			}

			if(this.chatMessagesChatId !== chatId) {
				this.chatMessages.forEach(revokeOptimisticMedia);
				this.chatMessages = [];
				this.chatMessagesChatId = chatId;
				this.chatMessagesLoaded = false;
				this.chatMessagesFetchedAt = 0;
				this.chatMessagesPagination = createMessagesPagination();
			}
		},
		primeChatDataFromInbox: function(chatData = {}) {
			if(! chatData?.chat_id) {
				return false;
			}

			this.chatId = chatData.chat_id;
			this.chatData = chatData;
			this.chatDataChatId = chatData.chat_id;
			return true;
		},
		prepareChatForRoute: function(chatId, options = {}) {
			this.ensureViewerScope();
			const { preferCache = true, primeChatData = null } = options;

			if(! chatId) {
				this.resetChatState(null);
				this.inboxStore.setActiveChatId(null);

				return false;
			}

			this.chatDataRequestToken++;
			this.chatMessagesRequestToken++;
			this.chatOlderMessagesRequestToken++;
			this.chatParticipantsRequestToken++;
			this.chatId = chatId;
			this.inboxStore.setActiveChatId(chatId);
			this.clearChatSlicesForTarget(chatId);

			const hasCachedChat = preferCache ? this.hydrateChatCache(chatId, { clearMissing: true }) : false;

			if(primeChatData?.chat_id === chatId && ! this.chatData?.chat_info) {
				this.primeChatDataFromInbox(primeChatData);
			}
			this.restorePendingTextMessages(chatId);

			return hasCachedChat || Boolean(primeChatData?.chat_id === chatId);
		},
		restorePendingTextMessages: function(chatId = this.chatId) {
			const viewerId = useAuthStore().userData?.id;
			if(!viewerId || !chatId || this.chatId !== chatId) return 0;

			let restored = 0;
			pendingTextMessagesForChat(viewerId, chatId).forEach((pendingMessage) => {
				const alreadyPresent = this.chatMessages.some((message) => messageClientUid(message) === pendingMessage.client_uid);
				if(alreadyPresent) return;

				const optimisticMessage = createOptimisticOutgoingMessage({
					chatId,
					userData: useAuthStore().userData || {},
					content: pendingMessage.content,
					parentMessage: pendingMessage.parent_message || null,
					parentId: pendingMessage.parent_id || null,
					clientUid: pendingMessage.client_uid,
				});
				optimisticMessage.meta.local_outgoing.stage = 'queued';
				optimisticMessage.meta.local_outgoing.retryable = true;
				this.appendMessage(optimisticMessage);
				restored++;
			});

			return restored;
		},
		flushPendingTextMessages: async function(chatId = this.chatId) {
			const viewerId = useAuthStore().userData?.id;
			if(!viewerId || !chatId || this.chatId !== chatId || (typeof navigator !== 'undefined' && navigator.onLine === false)) return 0;

			let sentCount = 0;
			for(const pendingMessage of pendingTextMessagesForChat(viewerId, chatId)) {
				try {
					await this.sendMessage({
						chat_id: chatId,
						content: pendingMessage.content,
						parent_id: pendingMessage.parent_id || null,
						...(pendingMessage.message_type ? { message_type: pendingMessage.message_type } : {}),
						client_uid: pendingMessage.client_uid,
						...(pendingMessage.parent_message ? { parent_message: pendingMessage.parent_message } : {}),
					});
					sentCount++;
				}
				catch(error) {
					if(isTemporaryMessageSendError(error)) break;
				}
			}

			return sentCount;
		},
		prefetchChatForRoute: function(chatId) {
			this.ensureViewerScope();
			const cacheScope = viewerChatCacheScope();

			if(! chatId || ! cacheScope) {
				return Promise.resolve(false);
			}

			const cachedChat = readMessengerCache(cacheScope, `${chatId}:data`, null, CHAT_CACHE_TTL);
			const cachedMessages = readMessengerCache(cacheScope, `${chatId}:messages`, null, CHAT_CACHE_TTL);

			if(hasConversationDetails(cachedChat?.data, chatId) && cachedMessages?.data) {
				return Promise.resolve(true);
			}

			const requestKey = `${cacheScope}:${chatId}`;

			if(messengerPrefetchRequests.has(requestKey)) {
				return messengerPrefetchRequests.get(requestKey);
			}

			const request = Promise.all([
				colibriAPI().messenger().getFrom(`chat/${chatId}`),
				colibriAPI().messenger().params({ limit: MESSAGE_PAGE_SIZE }).getFrom(`chat/${chatId}/messages`),
			]).then(([chatResponse, messagesResponse]) => {
				writeMessengerCache(cacheScope, `${chatId}:data`, chatResponse.data.data);
				writeMessengerCache(cacheScope, `${chatId}:messages`, {
					messages: messagesResponse.data.data || [],
					pagination: messagesResponse.data.meta?.pagination || createMessagesPagination(),
				});

				return true;
			}).catch(() => false).finally(() => {
				messengerPrefetchRequests.delete(requestKey);
			});

			messengerPrefetchRequests.set(requestKey, request);

			return request;
		},
		hydrateChatCache: function(chatId = this.chatId, options = {}) {
			this.ensureViewerScope();
			const { clearMissing = false } = options;

			if(! chatId) {
				return false;
			}

			const cacheScope = viewerChatCacheScope();
			const chatEntry = readMessengerCache(cacheScope, `${chatId}:data`, null, CHAT_CACHE_TTL);
			const messagesEntry = readMessengerCache(cacheScope, `${chatId}:messages`, null, CHAT_CACHE_TTL);
			const participantsEntry = readMessengerCache(cacheScope, `${chatId}:participants`, null, CHAT_CACHE_TTL);
			let hydrated = false;

			if(hasConversationDetails(chatEntry?.data, chatId)) {
				this.chatData = chatEntry.data;
				this.chatDataChatId = chatId;
				hydrated = true;
			}
			else if(clearMissing && this.chatDataChatId !== chatId) {
				this.chatData = {};
				this.chatDataChatId = null;
			}

			if(messagesEntry?.data && !(this.chatMessagesLoaded && this.chatMessagesChatId === chatId && this.chatMessages.length)) {
				const cachePayload = normalizeMessagesCachePayload(messagesEntry.data);

				this.chatMessages = mergeMessageLists([], cachePayload.messages);
				this.chatMessagesChatId = chatId;
				this.chatMessagesLoaded = true;
				this.chatMessagesFetchedAt = messagesEntry.timestamp || Date.now();
				this.chatMessagesPagination = cachePayload.pagination;
				hydrated = true;
			}
			else if(clearMissing && this.chatMessagesChatId !== chatId) {
				this.chatMessages = [];
				this.chatMessagesChatId = chatId;
				this.chatMessagesLoaded = false;
				this.chatMessagesFetchedAt = 0;
				this.chatMessagesPagination = createMessagesPagination();
			}

			if(Array.isArray(participantsEntry?.data)) {
				this.chatParticipants = participantsEntry.data;
				this.chatParticipantsChatId = chatId;
				hydrated = true;
			}
			else if(clearMissing && this.chatParticipantsChatId !== chatId) {
				this.chatParticipants = [];
				this.chatParticipantsChatId = null;
			}

			this.chatId = chatId;

			return hydrated;
		},
		persistChatCache: function() {
			this.ensureViewerScope();
			if(! this.chatId) {
				return false;
			}

			const cacheScope = viewerChatCacheScope();

			if(! cacheScope) {
				return false;
			}

			if(hasConversationDetails(this.chatData, this.chatId) && this.chatDataChatId === this.chatId) {
				writeMessengerCache(cacheScope, `${this.chatId}:data`, this.chatData);
			}

			if(this.chatMessagesChatId === this.chatId) {
				writeMessengerCache(cacheScope, `${this.chatId}:messages`, {
					messages: this.chatMessages.filter(message => !isLocalMessage(message)).slice(-100),
					pagination: this.chatMessagesPagination
				});
			}

			if(this.chatParticipantsChatId === this.chatId) {
				writeMessengerCache(cacheScope, `${this.chatId}:participants`, this.chatParticipants);
			}

			return true;
		},
		fetchChatData: async function(chatId, options = {}) {
			const { preferCache = true } = options;
			const targetChatId = chatId || this.chatId;

			if(! targetChatId) {
				return this.chatData;
			}

			if(preferCache) {
				this.hydrateChatCache(targetChatId);
			}

			const requestToken = ++this.chatDataRequestToken;

			await colibriAPI().messenger().getFrom(`chat/${targetChatId}`).then((response) => {
				if(requestToken !== this.chatDataRequestToken || this.chatId !== targetChatId) {
					return;
				}

				this.chatData = response.data.data;
				this.chatDataChatId = targetChatId;

				this.chatId = targetChatId;
				this.persistChatCache();
			}).catch(function(error) { throw new Error(error.response?.data?.message || error.message || 'Unable to load conversation.'); });

			return this.chatData;
		},
		fetchChatParticipants: async function() {
			const targetChatId = this.chatId;
			const requestToken = ++this.chatParticipantsRequestToken;

			if(! targetChatId) {
				return this.chatParticipants;
			}

			await colibriAPI().messenger().getFrom(`chat/${targetChatId}/participants`).then((response) => {
				if(requestToken !== this.chatParticipantsRequestToken || this.chatId !== targetChatId) {
					return;
				}

				this.chatParticipants = response.data.data;
				this.chatParticipantsChatId = targetChatId;
				this.persistChatCache();
			}).catch(function(error) {
				throw new Error(error.response?.data?.message || error.message || 'Unable to load participants.');
			});

			return this.chatParticipants;
		},
		markMessagesAsRead: function() {
			const targetChatId = this.chatId;

			if(! targetChatId) {
				return false;
			}

			this.inboxStore.markChatAsRead(targetChatId);

			colibriAPI().messenger().getFrom(`chat/${targetChatId}/read`).then(() => {
				if(this.chatId === targetChatId) {
					this.inboxStore.fetchUnreadCount();
				}
			}).catch(function(error) {
				alert(error.response.data.message);
			});
		},
		muteConversation: async function(durationMinutes) {
			const targetChatId = this.chatId;
			if(!targetChatId) return false;

			const response = await colibriAPI().messenger().with({ duration_minutes: Number(durationMinutes) }).sendTo(`chat/${targetChatId}/mute`);
			const mutedUntil = response.data.data?.muted_until || null;
			if(this.chatId !== targetChatId) return false;
			this.chatData.meta = { ...(this.chatData.meta || {}), is_muted: Boolean(mutedUntil), notifications_muted_until: mutedUntil };
			this.persistChatCache();
			return mutedUntil;
		},
		unmuteConversation: async function() {
			const targetChatId = this.chatId;
			if(!targetChatId) return false;

			await colibriAPI().messenger().delete(`chat/${targetChatId}/mute`);
			if(this.chatId !== targetChatId) return false;
			this.chatData.meta = { ...(this.chatData.meta || {}), is_muted: false, notifications_muted_until: null };
			this.persistChatCache();
			return true;
		},
		blockChatParticipant: async function() {
			const userId = this.chatData.chat_info?.id;
			if(!userId) return false;

			const response = await colibriAPI().relations().with({ blocked_id: userId }).sendTo('block/user');
			window.dispatchEvent(new CustomEvent('zulors:recommendations-invalidated', { detail: { userId: Number(userId) } }));
			const relationship = response.data.data?.relationship || {};
			const chatInfo = this.chatData.chat_info;
			chatInfo.meta = { ...(chatInfo.meta || {}), relationship: { ...(chatInfo.meta?.relationship || {}), ...relationship } };
			chatInfo.meta.relationship.block = { ...(chatInfo.meta.relationship.block || {}), is_blocked_by_viewer: Boolean(relationship.block?.blocking) };
			await this.fetchChatData(this.chatId, { preferCache: false });
			this.persistChatCache();
			return Boolean(relationship.block?.blocking);
		},
		fetchChatMessages: async function(options = {}) {
			const {
				preferCache = true,
				force = false,
				beforeId = null,
				aroundMessageId = null,
				limit = MESSAGE_PAGE_SIZE
			} = options;
			const targetChatId = this.chatId;
			const isLoadingOlder = Boolean(beforeId);
			const isTargetJump = Boolean(aroundMessageId);
			let hasCache = false;

			if(! targetChatId) {
				return this.chatMessages;
			}

			if(preferCache && ! force && ! isLoadingOlder) {
				hasCache = this.hydrateChatCache(targetChatId);
			}

			const requestToken = isLoadingOlder ? ++this.chatOlderMessagesRequestToken : ++this.chatMessagesRequestToken;

			if(isLoadingOlder) {
				this.chatMessagesPagination.isLoadingOlder = true;
			}
			const cursorAtStart = this.chatMessagesPagination.nextBeforeId;

			await colibriAPI().messenger().params({
				limit: limit,
				...(beforeId ? { before_id: beforeId } : {}),
				...(isTargetJump ? { around_message_id: aroundMessageId } : {})
			}).getFrom(`chat/${targetChatId}/messages`).then((response) => {
				if(requestToken !== (isLoadingOlder ? this.chatOlderMessagesRequestToken : this.chatMessagesRequestToken) || this.chatId !== targetChatId) {
					return;
				}

				const responseMessages = response.data.data || [];
				const responsePagination = response.data.meta?.pagination || {};
				const updatePagination = isLoadingOlder || (!this.chatMessagesPagination.isLoadingOlder && this.chatMessagesPagination.nextBeforeId === cursorAtStart);

				this.chatMessages = mergeMessageLists((isLoadingOlder || isTargetJump) ? responseMessages : this.chatMessages, (isLoadingOlder || isTargetJump) ? this.chatMessages : responseMessages);
				this.chatMessagesChatId = targetChatId;
				this.chatMessagesLoaded = true;
				this.chatMessagesFetchedAt = Date.now();
				this.chatMessagesPagination = {
					...this.chatMessagesPagination,
					hasMore: updatePagination ? Boolean(responsePagination.has_more) : this.chatMessagesPagination.hasMore,
					nextBeforeId: updatePagination ? (responsePagination.next_before_id || this.chatMessages.find(message => !isLocalMessage(message))?.id || null) : this.chatMessagesPagination.nextBeforeId,
					isLoadingOlder: !isLoadingOlder && this.chatMessagesPagination.isLoadingOlder,
					hasMoreNewer: isTargetJump ? Boolean(responsePagination.has_more_newer) : this.chatMessagesPagination.hasMoreNewer,
					targetMessageId: isTargetJump ? (responsePagination.target_message_id || Number(aroundMessageId)) : this.chatMessagesPagination.targetMessageId
				};
				this.persistChatCache();
			}).catch((error) => {
				if(isLoadingOlder && requestToken === this.chatOlderMessagesRequestToken) {
					this.chatMessagesPagination.isLoadingOlder = false;
				}

				if(! hasCache && ! this.chatMessagesLoaded && this.chatMessagesChatId !== targetChatId) {
					this.chatMessages = [];
				}

				if(!this.chatMessages.length) throw new Error(error.response?.data?.message || error.message || 'Unable to load messages.');
			});

			return this.chatMessages;
		},
		fetchOlderMessages: async function(options = {}) {
			const beforeId = this.chatMessagesPagination.nextBeforeId || this.chatMessages.find(message => !isLocalMessage(message))?.id || null;

			if(! beforeId || this.chatMessagesPagination.isLoadingOlder || ! this.chatMessagesPagination.hasMore) {
				return this.chatMessages;
			}

			return await this.fetchChatMessages({
				...options,
				preferCache: false,
				beforeId: beforeId
			});
		},
		sendMessage: async function(messageData = {}) {
			const targetChatId = this.chatId;
			const clientUid = messageData.client_uid || createChatClientUid();
			const authUser = useAuthStore().userData || {};
			const queuedPayload = {
				chat_id: targetChatId,
				content: String(messageData.content || ''),
				parent_id: messageData.parent_id || null,
				client_uid: clientUid,
				...(messageData.message_type ? { message_type: messageData.message_type } : {}),
				...(messageData.parent_message ? { parent_message: buildReplySnapshot(messageData.parent_message) } : {}),
			};
			const isQueueableText = (messageData.message_type || messageData.type || 'text') === 'text' && !messageData.media;
			const outboxSaved = isQueueableText && queuePendingTextMessage(authUser.id, queuedPayload);
			const existingOptimisticMessage = this.chatMessages.find((message) => isLocalMessage(message) && messageClientUid(message) === clientUid);
			const optimisticMessage = existingOptimisticMessage || createOptimisticOutgoingMessage({
				chatId: targetChatId,
				userData: authUser,
				content: messageData.content || '',
				messageType: messageData.message_type || messageData.type || 'text',
				parentMessage: messageData.parent_message || null,
				parentId: messageData.parent_id || null,
				clientUid: clientUid,
			});

			if(!existingOptimisticMessage) this.appendMessage(optimisticMessage);

			try {
				const response = await colibriAPI().messenger().with({
					chat_id: targetChatId,
					...messageData,
					client_uid: clientUid,
				}).sendTo('send');

				if(response.data.data) {
					if(isQueueableText) removePendingTextMessage(authUser.id, clientUid);
					if(this.chatId === targetChatId) {
						this.upsertMessage(response.data.data);
					}
					else {
						this.inboxStore.updateChatFromMessage(response.data.data, useAuthStore().userData.id, targetChatId);
					}
				}
			}
			catch(error) {
				const canQueueForRetry = isQueueableText && outboxSaved && isTemporaryMessageSendError(error);
				if(isQueueableText && !canQueueForRetry) removePendingTextMessage(authUser.id, clientUid);

				if(canQueueForRetry) {
					optimisticMessage.meta.local_outgoing.stage = 'queued';
					optimisticMessage.meta.local_outgoing.retryable = true;
				}
				else if(this.chatId === targetChatId) {
					this.removeMessage(optimisticMessage.id);
				}

				if(error.response) {
					throw new Error(error.response.data.message);
				}

				throw error;
			}
		},
		appendOptimisticMediaMessage: function(mediaData = {}) {
			const clientUid = mediaData.clientUid || createChatClientUid();
			if(this.chatMessages.some(message => messageClientUid(message) === clientUid)) return false;
			this.appendMessage(createOptimisticMediaMessage({
				chatId: this.chatId,
				userData: useAuthStore().userData || {},
				...mediaData,
				clientUid,
			}));
			return true;
		},
		setOptimisticMediaState: function(clientUid, state = {}) {
			const index = this.chatMessages.findIndex(message => isLocalMessage(message) && messageClientUid(message) === clientUid);
			if(index === -1) return false;
			const message = this.chatMessages[index];
			this.chatMessages.splice(index, 1, {
				...message,
				meta: { ...message.meta, local_outgoing: { ...message.meta.local_outgoing, ...state } },
			});
			return true;
		},
		rekeyOptimisticMedia: function(previousUid, nextUid) {
			const index = this.chatMessages.findIndex(message => isLocalMessage(message) && messageClientUid(message) === previousUid);
			if(index === -1) return false;
			const message = this.chatMessages[index];
			this.chatMessages.splice(index, 1, { ...message, meta: {
				...message.meta,
				client_uid: nextUid,
				local_outgoing: { ...message.meta.local_outgoing, client_uid: nextUid, stage: 'queued', progress: 0, error: null },
			} });
			return true;
		},
		removeOptimisticMediaByUid: function(clientUid) {
			const message = this.chatMessages.find(item => isLocalMessage(item) && messageClientUid(item) === clientUid);
			if(message) this.removeMessage(message.id);
		},
		forwardMessage: async function(sourceMessage, destinationChatId) {
			if(! sourceMessage?.id || ! destinationChatId) {
				throw new Error('Choose a valid message and destination conversation.');
			}

			const targetChatId = destinationChatId;
			const clientUid = createChatClientUid();

			try {
				const response = await colibriAPI().messenger().with({
					destination_chat_id: targetChatId,
					client_uid: clientUid,
				}).sendTo(`chat/message/${sourceMessage.id}/forward`);
				const forwardedMessage = response.data.data;

				if(this.chatId === targetChatId) {
					this.upsertMessage(forwardedMessage);
				} else {
					this.inboxStore.updateChatFromMessage(
						forwardedMessage,
						useAuthStore().userData.id,
						this.inboxStore.activeChatId
					);
				}

				return forwardedMessage;
			} catch(error) {
				if(error.response) {
					throw new Error(error.response.data.message);
				}

				throw error;
			}
		},
        sendMediaMessage: async function(mediaData) {
            const clientUid = mediaData.client_uid || createChatClientUid();
            if(mediaData.type === 'video') {
                const targetChatId = this.chatId;
                const updateMessage = message => {
                    if(this.chatId === targetChatId) this.upsertMessage(message);
                    else this.inboxStore.updateChatFromMessage(message, useAuthStore().userData.id, this.chatId);
                };
                let pendingMessage = null;
                try {
                    const result = await directVideoUpload({
                        file: mediaData.file,
                        options: {
                            client_uid: clientUid,
                            name: mediaData.name,
                            extension: mediaData.extension,
                            duration: mediaData.duration,
                            parent_id: mediaData.parent_id,
                        },
                        request: (action, payload) => AxiosAuth.post(`v1/chats/${targetChatId}/media/video/direct/${action}`, payload),
                        onCreated: upload => { pendingMessage = upload.message; updateMessage(pendingMessage); },
                        onProgress: progress => {
                            if(pendingMessage?.relations?.media) {
                                pendingMessage.relations.media.metadata.upload_progress = progress;
                                updateMessage({ ...pendingMessage });
                            }
                        },
                    });
                    if(result) { updateMessage(result.message); return; }
                }
                catch(error) {
                    if(pendingMessage?.relations?.media) {
                        pendingMessage.relations.media.metadata.processing_state = 'failed';
                        updateMessage({ ...pendingMessage });
                    }
                    throw error;
                }
                throw new Error('Direct video upload is unavailable. Please try again when storage upload is available.');
            }
            throw new Error('Use the resumable R2 attachment uploader for chat media. Media bytes are never sent through the chat API.');
            const formData = new FormData();
            const dateTime = new Date().toISOString();
            const targetChatId = this.chatId;

            formData.append('chat_id', targetChatId);
            formData.append('client_uid', clientUid);
            formData.append('media_type', mediaData.type);

            // In case if it's audio or video, we need to add the duration.
            if(mediaData.duration) {
                formData.append('media_duration', mediaData.duration);
            }

            if(mediaData.parent_id) {
                formData.append('parent_id', mediaData.parent_id);
            }

            formData.append('media', mediaData.file, mediaData.name || `Media-${dateTime}.${mediaData.extension}`);

            await colibriAPI().messenger().with(formData).withHeaders({
				'Content-Type': 'multipart/form-data'
			}).sendTo('send').then((response) => {
                if(response.data.data) {
                    if(this.chatId === targetChatId) {
                        this.upsertMessage(response.data.data);
                    }
                    else {
                        this.inboxStore.updateChatFromMessage(response.data.data, useAuthStore().userData.id, this.chatId);
                    }
                }
            }).catch(function(error) {
                if(error.response) {
                    throw new Error(error.response.data.message);
                }
            });
        },
        sendAudioMessage: async function(audioData = {}) {
            throw new Error('Use the resumable R2 attachment uploader for voice notes. Audio bytes are never sent through the chat API.');
            const authStore = useAuthStore();
            const targetChatId = this.chatId;
            const durationSeconds = Math.max(1, Math.ceil(Number(audioData.duration) || 1));
            const extension = audioData.extension || 'webm';
            const fileName = audioData.name || `voice-note-${Date.now()}.${extension}`;
            const clientUid = audioData.client_uid || createChatClientUid();
            const localMessageId = `local-${clientUid}`;
            const pendingState = buildPendingAudioLocalState({
                stage: 'uploading',
                uploadProgress: 0,
                clientUid: clientUid,
            });

            this.appendMessage(createPendingAudioMessage({
                localId: localMessageId,
                chatId: targetChatId,
                userData: authStore.userData || {},
                durationSeconds: durationSeconds,
                extension: extension,
                fileName: fileName,
                blobSize: audioData.file?.size || 0,
                parentMessage: audioData.parent_message || null,
                clientUid: clientUid,
            }));

            let serverMessageId = null;

            try {
                const initResponse = await colibriAPI().messenger().with({
                    chat_id: targetChatId,
                    parent_id: audioData.parent_id || null,
                    client_uid: clientUid,
                    duration_seconds: durationSeconds,
                    extension: extension,
                    mime_type: audioData.mime_type || audioData.file?.type || `audio/${extension}`,
                    file_name: fileName,
                }).sendTo('audio/init');

                const initializedMessage = withLocalAudioState(initResponse.data.data, pendingState);

                serverMessageId = initializedMessage.id;
                this.replaceTemporaryMessage(localMessageId, initializedMessage);

                const formData = new FormData();
                formData.append('audio', audioData.file, fileName);

                const uploadResponse = await colibriAPI().messenger().with(formData).withHeaders({
                    'Content-Type': 'multipart/form-data'
                }).uploadProgress((progressEvent) => {
                    const total = Number(progressEvent?.total || 0);
                    const loaded = Number(progressEvent?.loaded || 0);
                    const uploadProgress = total > 0 ? Math.round((loaded / total) * 100) : 0;

                    this.setLocalAudioState(serverMessageId, buildPendingAudioLocalState({
                        stage: 'uploading',
                        uploadProgress: Math.max(uploadProgress, 1),
                        clientUid: clientUid,
                    }));
                }).sendTo(`audio/${serverMessageId}/upload`);

                if(uploadResponse.status === 202) {
                    this.setLocalAudioState(serverMessageId, buildPendingAudioLocalState({
                        stage: 'processing',
                        uploadProgress: 100,
                        clientUid: clientUid,
                    }));
                }

                if(uploadResponse.data?.data) {
                    if(this.chatId === targetChatId) {
                        this.upsertMessage(uploadResponse.data.data);
                    }
                    else {
                        this.inboxStore.updateChatFromMessage(uploadResponse.data.data, authStore.userData.id, this.chatId);
                    }
                }

                return uploadResponse.data?.data || null;
            }
            catch(error) {
                if(serverMessageId) {
                    try {
                        await colibriAPI().messenger().with({}).sendTo(`audio/${serverMessageId}/fail`);
                    }
                    catch(requestError) {}

                    this.markMessageAsDeleted(serverMessageId);
                }
                else {
                    this.removeMessage(localMessageId);
                }

                this.inboxStore.scheduleUnreadStateSync(0);

                if(error.response) {
                    throw new Error(error.response.data.message);
                }

                throw error;
            }
        },
		deleteMessage: async function(messageId, deleteForAll = false) {
			let state = this;

			await colibriAPI().messenger().with({
				message_id: messageId,
				payload: {
					delete_for_all: deleteForAll
				}
			}).delete('chat/message/delete').then((response) => {
				if(! response.data.data.is_global_delete) {
					let messageIndex = state.chatMessages.findIndex((item) => {
						return item.id == messageId;
					});

					if(messageIndex !== -1) {
						state.chatMessages.splice(messageIndex, 1);
						state.persistChatCache();
					}
				}
			}).catch(function(error) {
				if(error.response) {
					alert(error.response.data.message);
				}
			});
		},
		archiveChat: async function(chatId) {
			await colibriAPI().messenger().delete(`chat/${chatId}/archive`).then((response) => {
				this.inboxStore.removeChatFromHistory(chatId);
				return this.inboxStore.fetchChatsArchive({ force: true, preferCache: false });
			}).catch(function(error) {
				if(error.response) {
					throw new Error(error.response.data.message);
				}
			});
		},
		unarchiveChat: async function(chatId) {
			await colibriAPI().messenger().delete(`chat/${chatId}/unarchive`).then((response) => {
				return Promise.all([
					this.inboxStore.fetchChatsHistory({ force: true, preferCache: false }),
					this.inboxStore.fetchChatsArchive({ force: true, preferCache: false }),
				]);
			}).catch(function(error) {
				if(error.response) {
					throw new Error(error.response.data.message);
				}
			});
		},
		clearChatConversation: async function() {
			let state = this;

			await colibriAPI().messenger().delete(`chat/${state.chatId}/clear`).then(function(response) {
				state.chatMessages = [];
				state.chatMessagesLoaded = true;
				state.chatMessagesFetchedAt = Date.now();
				state.chatMessagesPagination = createMessagesPagination();
				state.persistChatCache();
			}).catch(function(error) {
				if(error.response) {
					throw new Error(error.response.data.message);
				}
			});
		},
		deleteChat: async function() {
			let state = this;

			await colibriAPI().messenger().delete(`chat/${state.chatId}/delete`).then(function(response) {
				state.chatMessages = [];
				state.chatMessagesLoaded = true;
				state.chatMessagesFetchedAt = Date.now();
				state.chatMessagesPagination = createMessagesPagination();

				state.inboxStore.removeChatFromHistory(state.chatId);
			}).catch(function(error) {
				if(error.response) {
					throw new Error(error.response.data.message);
				}
			});
		},
		markMessageAsDeleted: async function(messageId) {
			let messageIndex = this.chatMessages.findIndex((item) => {
				return item.id == messageId;
			});

			if (messageIndex !== -1) {
				let deletedMessage = this.chatMessages[messageIndex];

				this.chatMessages.splice(messageIndex, 1, {
					...deletedMessage,
					content: '',
					relations: {
						...deletedMessage.relations,
						reactions: [],
						media: [],
						link_snapshot: null
					},
					meta: {
						...deletedMessage.meta,
						is_deleted: true
					}
				});

				this.inboxStore.markChatMessageAsDeleted(this.chatId, messageId);
				this.persistChatCache();
			}
		},
		addReaction: function(reactionId, messageId) {
			let state = this;

			colibriAPI().messenger().with({
				unified_id: reactionId,
				message_id: messageId
			}).sendTo('chat/message/add-reaction').then((response) => {
				let reactableMessage = state.chatMessages.find((item) => {
					return item.id == messageId;
				});

				if (reactableMessage) {
					reactableMessage.relations.reactions = response.data.data;
				}

			}).catch((error) => {
				if (error.response) {
					alert(error.response.data.message);
				}
			});
		},
		updateLastReadMessageForParticipant: function(data) {
			if(! this.chatData.relations?.participants?.length) {
				return false;
			}

			let participantData = this.chatData.relations.participants.find((p) => {
				return data.user_id == p.user_id;
			});

			if(participantData) {
				participantData.last_read_message_id = data.last_read_message_id;
				participantData.last_delivered_message_id = Math.max(Number(participantData.last_delivered_message_id || 0), Number(data.last_read_message_id || 0));
			}
		},
		updateLastDeliveredMessageForParticipant: function(data) {
			const participantData = this.chatData.relations?.participants?.find((participant) => Number(participant.user_id) === Number(data.user_id));

			if(participantData) {
				participantData.last_delivered_message_id = Math.max(Number(participantData.last_delivered_message_id || 0), Number(data.last_delivered_message_id || 0));
			}
		},
		syncMessageReactions: function(messageId, reactions = [], actorUserId = null) {
			let reactableMessage = this.chatMessages.find((item) => {
				return item.id == messageId;
			});

			if(reactableMessage) {
				const currentUserId = useAuthStore().userData.id;
				const currentReactions = reactableMessage.relations.reactions || [];

				reactableMessage.relations.reactions = reactions.map((reactionItem) => {
					const currentReaction = currentReactions.find((item) => {
						return item.unified_id === reactionItem.unified_id;
					});

					return {
						...reactionItem,
						has_reacted: (actorUserId == currentUserId) ? reactionItem.has_reacted : (currentReaction?.has_reacted || false)
					};
				});

				this.persistChatCache();
			}
		},
        removeMessage: function(messageId) {
            const messageIndex = this.chatMessages.findIndex((item) => {
                return item.id == messageId;
            });

            if(messageIndex !== -1) {
                revokeOptimisticMedia(this.chatMessages[messageIndex]);
                this.chatMessages.splice(messageIndex, 1);
                this.persistChatCache();
            }
        },
        replaceTemporaryMessage: function(tempMessageId, messageData = {}) {
			if(messageData?.chat_uuid && this.chatId && messageData.chat_uuid !== this.chatId) {
				this.inboxStore.updateChatFromMessage(messageData, useAuthStore().userData.id, this.chatId);

				return false;
			}

            const tempIndex = this.chatMessages.findIndex((item) => {
                return item.id == tempMessageId;
            });
            const existingIndex = this.chatMessages.findIndex((item) => {
                return item.id == messageData.id;
            });
            const sourceMessage = existingIndex !== -1
                ? this.chatMessages[existingIndex]
                : (tempIndex !== -1 ? this.chatMessages[tempIndex] : null);
            const nextMessage = inheritMessageOrder(sourceMessage, mergeIncomingAudioMessage(sourceMessage, messageData));

            if(sourceMessage && !isLocalMessage(nextMessage)) revokeOptimisticMedia(sourceMessage);

            if(existingIndex !== -1) {
                this.chatMessages.splice(existingIndex, 1, nextMessage);
            }
            else if(tempIndex !== -1) {
                this.chatMessages.splice(tempIndex, 1, nextMessage);
            }
            else {
                this.chatMessages.push(nextMessage);
            }

            const residualTempIndex = this.chatMessages.findIndex((item) => {
                return item.id == tempMessageId;
            });

            if(residualTempIndex !== -1 && tempMessageId != nextMessage.id) {
                this.chatMessages.splice(residualTempIndex, 1);
            }

            this.inboxStore.updateChatFromMessage(nextMessage, useAuthStore().userData.id, this.chatId);
            this.persistChatCache();
        },
        setLocalAudioState: function(messageId, localAudioState = null) {
            const messageIndex = this.chatMessages.findIndex((item) => {
                return item.id == messageId;
            });

            if(messageIndex === -1) {
                return false;
            }

            this.chatMessages.splice(messageIndex, 1, withLocalAudioState(this.chatMessages[messageIndex], localAudioState));
            this.persistChatCache();

            return true;
        },
		upsertMessage: function(messageData = {}) {
			if(messageData?.chat_uuid && this.chatId && messageData.chat_uuid !== this.chatId) {
				this.inboxStore.updateChatFromMessage(messageData, useAuthStore().userData.id, this.chatId);

				return false;
			}

			let messageIndex = findMatchingMessageIndex(this.chatMessages, messageData);

			if(messageIndex !== -1) {
				this.replaceTemporaryMessage(this.chatMessages[messageIndex].id, messageData);

				return;
			}

			messageIndex = this.chatMessages.findIndex((item) => {
				return item.id == messageData.id;
			});
            const nextMessage = messageIndex === -1
                ? messageData
                : inheritMessageOrder(this.chatMessages[messageIndex], mergeIncomingAudioMessage(this.chatMessages[messageIndex], messageData));

			if(messageIndex === -1) {
				this.appendMessage(nextMessage);
			}
			else {
				this.chatMessages.splice(messageIndex, 1, nextMessage);
				this.inboxStore.updateChatFromMessage(nextMessage, useAuthStore().userData.id, this.chatId);
				this.persistChatCache();
			}
		},
		appendMessage: function(messageData = {}) {
			if(messageData?.chat_uuid && this.chatId && messageData.chat_uuid !== this.chatId) {
				this.inboxStore.updateChatFromMessage(messageData, useAuthStore().userData.id, this.chatId);

				return false;
			}

			const pendingMessageIndex = findMatchingMessageIndex(this.chatMessages, messageData);

			if(pendingMessageIndex !== -1) {
				if(isLocalMessage(messageData) && !isLocalMessage(this.chatMessages[pendingMessageIndex])) return false;
				this.replaceTemporaryMessage(this.chatMessages[pendingMessageIndex].id, messageData);

				return false;
			}

			let state = this;

			if(state.chatMessages.some((item) => {
				return item.id == messageData.id;
			})) {
				state.upsertMessage(messageData);

				return false;
			}

            state.chatMessages.push(messageData);
            state.chatMessages = movePendingMediaToEnd(state.chatMessages);
			state.chatMessagesChatId = state.chatId;
			state.chatMessagesLoaded = true;
			state.inboxStore.updateChatFromMessage(messageData, useAuthStore().userData.id, state.chatId);
			state.persistChatCache();
		}
	}
});

if(typeof window !== 'undefined') {
	window.addEventListener('zulors:account-scope-changed', () => {
		try {
			useChatStore().resetForViewer();
		}
		catch(error) {}
	});
}

export { useChatStore };
