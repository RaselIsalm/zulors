import { defineStore } from 'pinia';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
import { useAuthStore } from '@M/store/auth/auth.store.js';
import { acknowledgeIncomingChatMessage } from '@/kernel/services/chat/message-delivery.js';

const CACHE_TTL = 1000 * 60 * 5;
const MESSENGER_PAGE_SIZE = 40;
const CACHE_NAMESPACE = 'colibri:mobile:messenger-inbox:v2:';
const LEGACY_CACHE_NAMESPACE = 'colibri:mobile:messenger-inbox:';
let unreadStateSyncTimer = null;
let unreadCountRequest = null;

function createListPagination() {
    return {
        limit: MESSENGER_PAGE_SIZE,
        hasMore: true,
        nextCursor: null,
        isLoading: false,
        isRefreshing: false,
        error: '',
        requestToken: 0,
    };
}

function listCacheKey(kind = 'chats-history', type = '') {
    return type ? `${kind}-${type}` : kind;
}

function cachedPagination(pagination = {}) {
    return {
        limit: pagination?.limit || MESSENGER_PAGE_SIZE,
        hasMore: pagination?.hasMore ?? true,
        nextCursor: pagination?.nextCursor || null,
    };
}

function normalizeCachedList(payload) {
    if(Array.isArray(payload?.data)) {
        return {
            items: payload.data,
            pagination: createListPagination(),
        };
    }

    return {
        items: Array.isArray(payload?.data?.items) ? payload.data.items : [],
        pagination: {
            ...createListPagination(),
            ...cachedPagination(payload?.data?.pagination),
        },
    };
}

function mergeListItems(existing = [], incoming = [], key = 'id') {
    const merged = [...existing];

    incoming.forEach((item) => {
        if(! item) return;
        const itemKey = item[key] ?? item.chat_id;
        const index = merged.findIndex((candidate) => (candidate?.[key] ?? candidate?.chat_id) === itemKey);

        if(index === -1) merged.push(item);
        else merged.splice(index, 1, item);
    });

    return merged;
}

function chatActivityValue(item) {
    const raw = item?.last_activity?.raw ?? item?.last_activity;
    const numeric = Number(raw);

    if(Number.isFinite(numeric)) return numeric;

    const parsed = Date.parse(raw || '');

    return Number.isFinite(parsed) ? parsed : 0;
}

function mergeChatItems(existing = [], incoming = []) {
    return mergeListItems(existing, incoming, 'chat_id').sort((left, right) => {
        const activityDifference = chatActivityValue(right) - chatActivityValue(left);

        if(activityDifference !== 0) return activityDifference;

        return Number(right?.chat_id || 0) - Number(left?.chat_id || 0);
    });
}

function currentViewerId() {
    const viewerId = useAuthStore().userData?.id;

    return viewerId ? String(viewerId) : null;
}

function cacheKey(key) {
    const viewerId = currentViewerId();

    return viewerId ? `${CACHE_NAMESPACE}viewer-${viewerId}:${key}` : null;
}

function readCache(key) {
    const storageKey = cacheKey(key);

    if(typeof window === 'undefined' || ! window.localStorage || ! storageKey) {
        return null;
    }

    try {
        let payload = JSON.parse(window.localStorage.getItem(storageKey));

        if(! payload || ! Object.prototype.hasOwnProperty.call(payload, 'data')) {
            return null;
        }

        return payload;
    }
    catch(error) {
        return null;
    }
}

function writeCache(key, data) {
    const storageKey = cacheKey(key);

    if(typeof window === 'undefined' || ! window.localStorage || ! storageKey) {
        return;
    }

    try {
        window.localStorage.setItem(storageKey, JSON.stringify({
            timestamp: Date.now(),
            data: data
        }));
    }
    catch(error) {}
}

function isFresh(timestamp) {
    return timestamp && ((Date.now() - timestamp) < CACHE_TTL);
}

function purgeLegacyInboxCache() {
    try {
        if(typeof window === 'undefined' || ! window.localStorage) {
            return;
        }

        for(let index = window.localStorage.length - 1; index >= 0; index--) {
            const key = window.localStorage.key(index);

            if(key?.startsWith(LEGACY_CACHE_NAMESPACE) && ! key.startsWith(CACHE_NAMESPACE)) {
                window.localStorage.removeItem(key);
            }
        }
    }
    catch(error) {}
}

purgeLegacyInboxCache();

const useInboxStore = defineStore('mobile_chats_inbox', {
    state: () => {
        return {
            typingByChat: {},
            cacheViewerId: currentViewerId(),
            chatsHistory: [],
            groupsHistory: [],
            chatsArchive: [],
            chatRequests: [],
            chatRequestsCount: 0,
            activeChatId: null,
            chatsHistoryLoaded: false,
            chatsHistoryFetchedAt: 0,
            groupsHistoryLoaded: false,
            groupsHistoryFetchedAt: 0,
            chatsArchiveLoaded: false,
            chatsArchiveFetchedAt: 0,
            chatRequestsLoaded: false,
            chatRequestsFetchedAt: 0,
            chatRequestsCountLoaded: false,
            chatRequestsCountFetchedAt: 0,
            chatsHistoryPagination: createListPagination(),
            groupsHistoryPagination: createListPagination(),
            chatsArchivePagination: createListPagination(),
            chatRequestsPagination: createListPagination(),
            messengerSearchLoaded: false,
            messengerSearchFetchedAt: 0,
            unreadCount: {
				formatted: 0,
				raw: 0
			},
            handledIncomingMessageIds: [],
            messengerSearch: {
                recents: [],
                suggestions: []
            }
        };
    },
    actions: {
        ensureViewerScope: function() {
            if(this.cacheViewerId !== currentViewerId()) {
                this.$reset();
            }
        },
        resetForViewer: function() {
            this.$reset();
        },
        setActiveChatId: function(chatId = null) {
            this.ensureViewerScope();
            this.activeChatId = chatId || null;
        },
        findChatById: function(chatId) {
            if(! chatId) {
                return null;
            }

            return this.chatsHistory.find((chatData) => {
                return chatData.chat_id == chatId;
            }) || this.groupsHistory.find((chatData) => {
                return chatData.chat_id == chatId;
            }) || this.chatsArchive.find((chatData) => {
                return chatData.chat_id == chatId;
            }) || null;
        },
        getListPagination: function(type = 'all', list = 'history') {
            if(list === 'archive') return this.chatsArchivePagination;
            if(list === 'requests') return this.chatRequestsPagination;
            return type === 'group' ? this.groupsHistoryPagination : this.chatsHistoryPagination;
        },
        hydrateChatsHistoryCache: function(type = 'all') {
            this.ensureViewerScope();
            const isGroup = type === 'group';
            const loadedKey = isGroup ? 'groupsHistoryLoaded' : 'chatsHistoryLoaded';
            const paginationTarget = isGroup ? 'groupsHistoryPagination' : 'chatsHistoryPagination';

            if(this[loadedKey] || this[paginationTarget].isLoading) return this[loadedKey];

            let payload = readCache(listCacheKey('chats-history', type));

            if(! payload) {
                return false;
            }

            const cached = normalizeCachedList(payload);
            const target = isGroup ? 'groupsHistory' : 'chatsHistory';

            this[target] = cached.items;
            this[paginationTarget] = cached.pagination;
            this[loadedKey] = true;
            this[isGroup ? 'groupsHistoryFetchedAt' : 'chatsHistoryFetchedAt'] = payload.timestamp || Date.now();

            return true;
        },
        hydrateChatsArchiveCache: function() {
            this.ensureViewerScope();
            if(this.chatsArchiveLoaded || this.chatsArchivePagination.isLoading) return this.chatsArchiveLoaded;
            let payload = readCache('chats-archive');

            if(! payload) {
                return false;
            }

            const cached = normalizeCachedList(payload);
            this.chatsArchive = cached.items;
            this.chatsArchivePagination = cached.pagination;
            this.chatsArchiveLoaded = true;
            this.chatsArchiveFetchedAt = payload.timestamp || Date.now();

            return true;
        },
        hydrateChatRequestsCache: function() {
            this.ensureViewerScope();
            if(this.chatRequestsLoaded || this.chatRequestsPagination.isLoading) return this.chatRequestsLoaded;
            let payload = readCache('chat-requests');

            if(! payload) {
                return false;
            }

            const cached = normalizeCachedList(payload);
            this.chatRequests = cached.items;
            this.chatRequestsPagination = cached.pagination;
            this.chatRequestsLoaded = true;
            this.chatRequestsFetchedAt = payload.timestamp || Date.now();

            return true;
        },
        hydrateChatRequestsCountCache: function() {
            this.ensureViewerScope();
            let payload = readCache('chat-requests-count');

            if(! payload) {
                return false;
            }

            this.chatRequestsCount = payload.data || 0;
            this.chatRequestsCountLoaded = true;
            this.chatRequestsCountFetchedAt = payload.timestamp || Date.now();

            return true;
        },
        hydrateMessengerSearchCache: function() {
            this.ensureViewerScope();
            let payload = readCache('messenger-search');

            if(! payload) {
                return false;
            }

            this.messengerSearch = {
                recents: payload.data?.recents || [],
                suggestions: payload.data?.suggestions || []
            };
            this.messengerSearchLoaded = true;
            this.messengerSearchFetchedAt = payload.timestamp || Date.now();

            return true;
        },
        persistChatsHistoryCache: function(type = 'all') {
            this.ensureViewerScope();
            const isGroup = type === 'group';
            const items = isGroup ? this.groupsHistory : this.chatsHistory;
            const pagination = isGroup ? this.groupsHistoryPagination : this.chatsHistoryPagination;
            const timestamp = Date.now();

            this[isGroup ? 'groupsHistoryLoaded' : 'chatsHistoryLoaded'] = true;
            this[isGroup ? 'groupsHistoryFetchedAt' : 'chatsHistoryFetchedAt'] = timestamp;
            writeCache(listCacheKey('chats-history', type), {
                items: items,
                pagination: cachedPagination(pagination),
            });
        },
        persistChatRequestsCache: function() {
            this.ensureViewerScope();
            this.chatRequestsLoaded = true;
            this.chatRequestsFetchedAt = Date.now();
            writeCache('chat-requests', {
                items: this.chatRequests,
                pagination: cachedPagination(this.chatRequestsPagination),
            });
        },
        persistMessengerSearchCache: function() {
            this.ensureViewerScope();
            this.messengerSearchLoaded = true;
            this.messengerSearchFetchedAt = Date.now();
            writeCache('messenger-search', this.messengerSearch);
        },
        fetchChatRequests: async function(options = {}) {
            this.ensureViewerScope();
            let { force = false, preferCache = true, append = false } = options;

            if(preferCache && ! force && ! append) {
                if(this.chatRequestsLoaded && isFresh(this.chatRequestsFetchedAt)) {
                    return this.chatRequests;
                }

                if(! this.chatRequestsLoaded) {
                    this.hydrateChatRequestsCache();
                }
            }

            const pagination = this.chatRequestsPagination;
            if(pagination.isLoading || (append && ! pagination.hasMore)) return this.chatRequests;

            const requestToken = ++pagination.requestToken;
            pagination.isLoading = true;
            pagination.isRefreshing = ! append;
            pagination.error = '';
            const params = {
                limit: pagination.limit,
                ...(append && pagination.nextCursor ? { cursor: pagination.nextCursor } : {}),
            };

            return await colibriAPI().messenger().params(params).getFrom('chats/requests').then((response) => {
                if(requestToken !== pagination.requestToken) return this.chatRequests;

                const incoming = Array.isArray(response.data.data) ? response.data.data : [];
                this.chatRequests = append ? mergeListItems(this.chatRequests, incoming) : incoming;
                const responsePagination = response.data.meta?.pagination || {};
                pagination.hasMore = Boolean(responsePagination.has_more);
                pagination.nextCursor = responsePagination.next_cursor || null;
                this.persistChatRequestsCache();

                return this.chatRequests;
            }).catch((error) => {
                if(requestToken === pagination.requestToken) pagination.error = error?.response?.data?.message || error?.message || 'Unable to load chat requests.';
                if(! this.chatRequestsLoaded) {
                    this.chatRequests = [];
                }

                return this.chatRequests;
            }).finally(() => {
                if(requestToken === pagination.requestToken) {
                    pagination.isLoading = false;
                    pagination.isRefreshing = false;
                }
            });
        },
        fetchChatRequestsCount: async function(options = {}) {
            this.ensureViewerScope();
            let { force = false, preferCache = true } = options;

            if(preferCache && ! force) {
                if(this.chatRequestsCountLoaded && isFresh(this.chatRequestsCountFetchedAt)) {
                    return this.chatRequestsCount;
                }

                if(! this.chatRequestsCountLoaded) {
                    this.hydrateChatRequestsCountCache();
                }
            }

            return await colibriAPI().messenger().getFrom('chats/requests/count').then((response) => {
                this.chatRequestsCount = response.data.data.count;
                this.chatRequestsCountLoaded = true;
                this.chatRequestsCountFetchedAt = Date.now();
                writeCache('chat-requests-count', this.chatRequestsCount);

                return this.chatRequestsCount;
            }).catch(() => {
                if(! this.chatRequestsCountLoaded) {
                    this.chatRequestsCount = 0;
                }

                return this.chatRequestsCount;
            });
        },
        fetchChatsHistory: async function(options = {}) {
            this.ensureViewerScope();
            let { force = false, preferCache = true, append = false, type = 'all' } = options;
            const isGroup = type === 'group';
            type = isGroup ? 'group' : 'all';
            const itemsKey = isGroup ? 'groupsHistory' : 'chatsHistory';
            const loadedKey = isGroup ? 'groupsHistoryLoaded' : 'chatsHistoryLoaded';
            const fetchedKey = isGroup ? 'groupsHistoryFetchedAt' : 'chatsHistoryFetchedAt';

            if(preferCache && ! force && ! append) {
                if(this[loadedKey] && isFresh(this[fetchedKey])) {
                    return this[itemsKey];
                }

                if(! this[loadedKey]) {
                    this.hydrateChatsHistoryCache(type);
                }
            }

            const pagination = this.getListPagination(type);
            const hadOlderPages = ! append && Boolean(pagination.nextCursor) && this[itemsKey].length > pagination.limit;
            if(pagination.isLoading || (append && ! pagination.hasMore)) return this[itemsKey];

            const requestToken = ++pagination.requestToken;
            const viewer = this.cacheViewerId;
            const isCurrentRequest = () => viewer === currentViewerId()
                && pagination === this.getListPagination(type)
                && requestToken === pagination.requestToken;
            pagination.isLoading = true;
            pagination.isRefreshing = ! append;
            pagination.error = '';
            const params = {
                limit: pagination.limit,
                ...(isGroup ? { type: 'group' } : {}),
                ...(append && pagination.nextCursor ? { cursor: pagination.nextCursor } : {}),
            };

            return await colibriAPI().messenger().params(params).getFrom('chats').then((response) => {
                if(! isCurrentRequest()) return this[itemsKey];

                const incoming = Array.isArray(response.data.data) ? response.data.data : [];
                this[itemsKey] = append || hadOlderPages ? mergeChatItems(this[itemsKey], incoming) : incoming;
                const responsePagination = response.data.meta?.pagination || {};
                if(! hadOlderPages) {
                    pagination.hasMore = Boolean(responsePagination.has_more);
                    pagination.nextCursor = responsePagination.next_cursor || null;
                }
                this.persistChatsHistoryCache(type);

                return this[itemsKey];
            }).catch((error) => {
                if(! isCurrentRequest()) return this[itemsKey];
                pagination.error = error?.response?.data?.message || error?.message || 'Unable to load chats.';
                if(! this[loadedKey]) {
                    this[itemsKey] = [];
                }

                return this[itemsKey];
            }).finally(() => {
                if(requestToken === pagination.requestToken) {
                    pagination.isLoading = false;
                    pagination.isRefreshing = false;
                }
            });
        },
        fetchUnreadCount: function() {
            this.ensureViewerScope();
            const viewer = currentViewerId();
            if (!viewer) return Promise.resolve(this.unreadCount);
            if (unreadCountRequest?.viewer === viewer) return unreadCountRequest.promise;

            const countAtStart = this.unreadCount;
            const promise = colibriAPI().messenger().getFrom('unread/count').then((response) => {
                if (viewer === currentViewerId() && this.unreadCount === countAtStart && response.data.data) {
                    this.unreadCount = response.data.data;
                }
                return this.unreadCount;
            }).catch(() => this.unreadCount).finally(() => {
                if (unreadCountRequest?.promise === promise) unreadCountRequest = null;
            });
            unreadCountRequest = { viewer, promise };
            return promise;
        },
        syncUnreadState: async function() {
            const refreshOptions = { force: true, preferCache: false };
            await Promise.all([
                this.fetchUnreadCount(),
                this.fetchChatsHistory(refreshOptions),
                ...(this.groupsHistoryLoaded ? [this.fetchChatsHistory({ ...refreshOptions, type: 'group' })] : [])
            ]);

            return {
                unreadCount: this.unreadCount,
                chatsHistory: this.chatsHistory
            };
        },
        scheduleUnreadStateSync: function(delay = 1200) {
            if(typeof window === 'undefined') {
                return this.syncUnreadState();
            }

            if(unreadStateSyncTimer) {
                window.clearTimeout(unreadStateSyncTimer);
            }

            unreadStateSyncTimer = window.setTimeout(() => {
                this.syncUnreadState();
            }, delay);
        },
        rememberIncomingMessage: function(messageId) {
            if(! messageId) {
                return true;
            }

            if(this.handledIncomingMessageIds.includes(messageId)) {
                return false;
            }

            this.handledIncomingMessageIds.push(messageId);
            this.handledIncomingMessageIds = this.handledIncomingMessageIds.slice(-80);

            return true;
        },
        handleIncomingMessageNotification: function(messageData, currentUserId, activeChatId = null) {
            if(! messageData?.id || ! messageData?.chat_uuid) {
                this.scheduleUnreadStateSync(0);

                return false;
            }

            let senderId = messageData.user_id ?? messageData.user?.id ?? messageData.relations?.sender?.id;

            if(senderId == currentUserId) {
                return false;
            }

            acknowledgeIncomingChatMessage(messageData, currentUserId);

            let isActiveChat = activeChatId == messageData.chat_uuid;
            let isNewMessage = this.rememberIncomingMessage(messageData.id);
            let chatExists = [...this.chatsHistory, ...this.groupsHistory].some((item) => {
                return item.chat_id == messageData.chat_uuid;
            });

            if(chatExists) {
                this.updateChatFromMessage(messageData, currentUserId, activeChatId);
                this.scheduleUnreadStateSync(1800);
            }
            else {
                if(isNewMessage && ! isActiveChat) {
                    this.unreadCount.raw = Number(this.unreadCount?.raw || 0) + 1;
                    this.unreadCount.formatted = this.formatCounter(this.unreadCount.raw);
                }

                this.scheduleUnreadStateSync(250);
            }

            return isNewMessage && ! isActiveChat;
        },
        markChatAsRead: function(chatId) {
            let chatData = [...this.chatsHistory, ...this.groupsHistory].find((item) => {
                return item.chat_id == chatId;
            });

            let chatUnreadCount = Number(chatData?.unread_messages_count?.raw || 0);

            if(chatData) {
                this.unreadCount.raw = Math.max(0, Number(this.unreadCount?.raw || 0) - chatUnreadCount);
                this.unreadCount.formatted = this.formatCounter(this.unreadCount.raw);
                chatData.unread_messages_count = { raw: 0, formatted: 0 };
                this.syncChatHistoryItem(chatData);
            }
        },
        syncChatHistoryItem: function(chatData, moveToFront = false) {
            for(const [type, items, loaded] of [
                ['all', this.chatsHistory, this.chatsHistoryLoaded],
                ['group', this.groupsHistory, this.groupsHistoryLoaded],
            ]) {
                const index = items.findIndex(item => item.chat_id == chatData.chat_id);

                if(index !== -1) {
                    if(moveToFront) {
                        items.splice(index, 1);
                        items.unshift(chatData);
                    }
                    else {
                        items.splice(index, 1, chatData);
                    }
                }
                else if(moveToFront && loaded && (type === 'all' || chatData.is_group || chatData.type === 'group')) {
                    items.unshift(chatData);
                }
                else {
                    continue;
                }

                this.persistChatsHistoryCache(type);
            }
        },
        updateChatFromMessage: function(messageData, currentUserId, activeChatId = null) {
            let listKey = 'chatsHistory';
            let chatIndex = this.chatsHistory.findIndex((item) => item.chat_id == messageData.chat_uuid);

            if(chatIndex === -1) {
                listKey = 'groupsHistory';
                chatIndex = this.groupsHistory.findIndex((item) => item.chat_id == messageData.chat_uuid);
            }

            if(chatIndex === -1) {
                this.syncUnreadState();

                return false;
            }

            let chatData = this[listKey][chatIndex];
            if (Number(chatData.last_message_id) > Number(messageData.id)) return true;
            let senderId = messageData.user_id ?? messageData.user?.id ?? messageData.relations?.sender?.id;
            let isSender = senderId == currentUserId;
            let isActiveChat = activeChatId == messageData.chat_uuid;
            let chatUnreadCount = Number(chatData.unread_messages_count?.raw || 0);
            let totalUnreadCount = Number(this.unreadCount?.raw || 0);
            let alreadyCurrentMessage = chatData.last_message_id == messageData.id;

            chatData.unread_messages_count = {
                raw: chatUnreadCount,
                formatted: this.formatCounter(chatUnreadCount)
            };

            this.unreadCount = {
                raw: totalUnreadCount,
                formatted: this.formatCounter(totalUnreadCount)
            };

            chatData.last_message_id = messageData.id;
            chatData.last_message = this.getMessagePreview(messageData, isSender);
            chatData.last_ad_title = messageData.relations?.ad_context?.title || null;
            chatData.last_message_type = messageData.type || null;
            chatData.last_message_is_mine = isSender;
            chatData.is_deleted = messageData.meta?.is_deleted || false;
            chatData.last_activity = {
                time_ago: '0s',
                raw: Date.now(),
                formatted: ''
            };

            if(! isSender && ! isActiveChat && ! alreadyCurrentMessage) {
                chatData.unread_messages_count.raw = chatData.unread_messages_count.raw + 1;
                chatData.unread_messages_count.formatted = this.formatCounter(chatData.unread_messages_count.raw);
                this.unreadCount.raw = this.unreadCount.raw + 1;
                this.unreadCount.formatted = this.formatCounter(this.unreadCount.raw);
            }

            this.syncChatHistoryItem(chatData, true);
        },
        markChatMessageAsDeleted: function(chatId, messageId) {
            let listKey = 'chatsHistory';
            let chatIndex = this.chatsHistory.findIndex((item) => item.chat_id == chatId);

            if(chatIndex === -1) {
                listKey = 'groupsHistory';
                chatIndex = this.groupsHistory.findIndex((item) => item.chat_id == chatId);
            }

            if(chatIndex === -1) {
                return false;
            }

            let chatData = this[listKey][chatIndex];
            if (Number(chatData.last_message_id) > Number(messageId)) return true;

            if(chatData.last_message_id && chatData.last_message_id != messageId) {
                return false;
            }

            chatData.last_message_id = messageId;
            chatData.last_message = '';
            chatData.last_ad_title = null;
            chatData.last_message_type = null;
            chatData.is_deleted = true;

            this.syncChatHistoryItem(chatData);
        },
        getMessagePreview: function(messageData, isSender = false) {
            let previewText = '';

            if(messageData.content) {
                previewText = messageData.content;
            }
            else if(messageData.relations?.ad_context?.title) {
                const preview = document.createElement('span');
                preview.textContent = messageData.relations.ad_context.title;
                previewText = preview.innerHTML;
            }
            else if(messageData.type === 'image') {
                previewText = __t('labels.image');
            }
            else if(messageData.type === 'audio') {
                previewText = __t('labels.audio');
            }
            else if(['video_circle', 'video'].includes(messageData.type)) {
                previewText = __t('labels.video');
            }
            else if(messageData.type === 'document') {
                previewText = __t('labels.document');
            }
            else if(messageData.type === 'location') {
                previewText = __t('labels.location');
            }
            else if(messageData.type === 'call') {
                previewText = messageData.content || 'Voice call';
            }

            if(isSender && previewText) {
                return `${__t('labels.you')}: ${previewText}`;
            }

            return previewText;
        },
        formatCounter: function(count) {
            if(count >= 1000000) {
                return `${Math.floor(count / 1000000)}M`;
            }

            if(count >= 1000) {
                return `${Math.floor(count / 1000)}K`;
            }

            return count;
        },
        fetchSearchBootstrap: async function(options = {}) {
            this.ensureViewerScope();
            let { force = false, preferCache = true } = options;

            if(preferCache && ! force) {
                if(this.messengerSearchLoaded && isFresh(this.messengerSearchFetchedAt)) {
                    return this.messengerSearch;
                }

                if(! this.messengerSearchLoaded) {
                    this.hydrateMessengerSearchCache();
                }
            }

            return await colibriAPI().messenger().getFrom('search/bootstrap').then((response) => {
                this.messengerSearch.recents = response.data.data.recents;
                this.messengerSearch.suggestions = response.data.data.suggestions;
                this.persistMessengerSearchCache();

                return response.data.data;
            }).catch(() => {
                if(! this.messengerSearchLoaded) {
                    this.messengerSearch.recents = [];
                    this.messengerSearch.suggestions = [];
                }

                return this.messengerSearch;
            });
        },
        searchMessenger: async function(query) {
            return await colibriAPI().messenger().params({
                q: query
            }).getFrom('search').then((response) => {
                return response.data.data;
            }).catch(() => {
                return {
                    chats: [],
                    users: []
                };
            });
        },
        storeSearchRecent: async function(userId) {
            this.ensureViewerScope();
            return await colibriAPI().messenger().with({
                user_id: userId
            }).sendTo('search/recent').then((response) => {
                this.messengerSearch.recents = response.data.data.recents;
                this.persistMessengerSearchCache();

                return response.data.data.recents;
            });
        },
        deleteSearchRecent: async function(userId) {
            this.ensureViewerScope();
            return await colibriAPI().messenger().delete(`search/recent/${userId}`).then((response) => {
                this.messengerSearch.recents = response.data.data.recents;
                this.persistMessengerSearchCache();

                return response.data.data.recents;
            });
        },
        clearSearchRecents: async function() {
            this.ensureViewerScope();
            return await colibriAPI().messenger().delete('search/recent').then((response) => {
                this.messengerSearch.recents = [];
                this.persistMessengerSearchCache();

                return response.data.data.recents;
            });
        },
        removeChatFromHistory: function(chatId) {
            for(const [type, items] of [['all', this.chatsHistory], ['group', this.groupsHistory]]) {
                const chatIndex = items.findIndex(item => item.chat_id == chatId);
                if(chatIndex !== -1) {
                    items.splice(chatIndex, 1);
                    this.persistChatsHistoryCache(type);
                }
            }
        },
        fetchChatsArchive: async function(options = {}) {
            this.ensureViewerScope();
            let { force = false, preferCache = true, append = false } = options;

            if(preferCache && ! force && ! append) {
                if(this.chatsArchiveLoaded && isFresh(this.chatsArchiveFetchedAt)) {
                    return this.chatsArchive;
                }

                if(! this.chatsArchiveLoaded) {
                    this.hydrateChatsArchiveCache();
                }
            }

            const pagination = this.chatsArchivePagination;
            const hadOlderPages = ! append && Boolean(pagination.nextCursor) && this.chatsArchive.length > pagination.limit;
            if(pagination.isLoading || (append && ! pagination.hasMore)) return this.chatsArchive;

            const requestToken = ++pagination.requestToken;
            pagination.isLoading = true;
            pagination.isRefreshing = ! append;
            pagination.error = '';
            const params = {
                limit: pagination.limit,
                ...(append && pagination.nextCursor ? { cursor: pagination.nextCursor } : {}),
            };

            return await colibriAPI().messenger().params(params).getFrom('archive').then((response) => {
                if(requestToken !== pagination.requestToken) return this.chatsArchive;

                const incoming = Array.isArray(response.data.data) ? response.data.data : [];
                this.chatsArchive = append || hadOlderPages ? mergeChatItems(this.chatsArchive, incoming) : incoming;
                const responsePagination = response.data.meta?.pagination || {};
                if(! hadOlderPages) {
                    pagination.hasMore = Boolean(responsePagination.has_more);
                    pagination.nextCursor = responsePagination.next_cursor || null;
                }
                this.chatsArchiveLoaded = true;
                this.chatsArchiveFetchedAt = Date.now();
                writeCache('chats-archive', {
                    items: this.chatsArchive,
                    pagination: cachedPagination(pagination),
                });

                return this.chatsArchive;
            }).catch((error) => {
                pagination.error = error?.response?.data?.message || error?.message || 'Unable to load archived chats.';
                if(! this.chatsArchiveLoaded) {
                    this.chatsArchive = [];
                }

                return this.chatsArchive;
            }).finally(() => {
                if(requestToken === pagination.requestToken) {
                    pagination.isLoading = false;
                    pagination.isRefreshing = false;
                }
            });
        }
    }
});

if(typeof window !== 'undefined') {
    window.addEventListener('zulors:account-scope-changed', () => {
        try {
            useInboxStore().resetForViewer();
        }
        catch(error) {}
    });
}

export { useInboxStore };
