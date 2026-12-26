import { acknowledgeIncomingChatMessage } from './message-delivery.js';
import { revokeOptimisticMedia } from '../../helpers/chat/message-identity.js';
import { newestVisibleMessage } from '../../helpers/chat/history-cursor.js';
import { colibriEventBus } from '../../events/bus/index.js';

const running = new WeakMap();
const dedupe = new WeakMap();
export function syncActions(getUser, api) {
    return {
        publishTyping: function(payload) {
            const chatId = this.chatId;
            if (!chatId) return;
            api().messenger().with({ data: payload.data, expected_actor_id: getUser()?.id })
                .sendTo('chat/' + chatId + '/typing').catch(() => {});
        },
        applyChatChange: function(change) {
            let seen = dedupe.get(this);
            if (!seen) { seen = new Set(); dedupe.set(this, seen); }
            if (seen.has(change.event_id)) return;
            seen.add(change.event_id);
            if (seen.size > 500) seen.delete(seen.values().next().value);
            const { kind, data, chat_uuid: chatId } = change;
            const active = this.chatId === chatId;
            if (active) {
                const ids = data.message_ids || [data.message_id || data.id].filter(Boolean);
                for (const id of ids) this.messageChangeVersions[String(id)] = ++this.chatChangeVersion;
            }
            if (['chat.message.received', 'chat.media.ready'].includes(kind) && data.id && !data.is_hidden) {
                if (active) this.upsertMessage(data);
                colibriEventBus.emit('messenger-media:updated', data);
                this.inboxStore.updateChatFromMessage(data, getUser()?.id, null);
                if (kind === 'chat.message.received' && !data.meta?.is_deleted) acknowledgeIncomingChatMessage(data, getUser()?.id);
            } else if (kind === 'chat.messages.hidden' || data.is_hidden) {
                const ids = data.message_ids || [data.message_id];
                if (active) {
                    const hidden = new Set(ids.map(String));
                    this.chatMessages.filter(message => hidden.has(String(message.id))).forEach(revokeOptimisticMedia);
                    for (const message of this.chatMessages) if (hidden.has(String(message.relations?.parent?.id))) message.relations.parent = null;
                    this.chatMessages = this.chatMessages.filter(message => !hidden.has(String(message.id)));
                }
                this.clearChatCache?.(chatId);
                this.inboxStore.scheduleUnreadStateSync?.(100);
            } else if (kind === 'chat.message.deleted') {
                if (active) this.markMessageAsDeleted(data.message_id);
                this.inboxStore.markChatMessageAsDeleted(chatId, data.message_id);
            } else if (active && kind === 'chat.message.read') this.updateLastReadMessageForParticipant(data);
            else if (active && kind === 'chat.message.delivered') this.updateLastDeliveredMessageForParticipant(data);
            else if (active && kind === 'chat.message.reactions.updated') this.syncMessageReactions(data.message_id, data.reactions, getUser()?.id);
        },
        syncChatChanges: async function() {
            const chatId = this.chatId;
            const actor = getUser()?.id;
            if (!chatId || !actor || globalThis.navigator?.onLine === false) return;
            const key = `${actor}:${chatId}`;
            if (running.get(this) === key) return;
            running.set(this, key);
            try {
                let more = true;
                while (more && this.chatId === chatId && getUser()?.id === actor) {
                    const cursor = this.chatSyncCursors[chatId] || 0;
                    const response = await api().messenger().params({ cursor, limit: 100 }).getFrom(`chat/${chatId}/sync`);
                    if (this.chatId !== chatId || getUser()?.id !== actor) return;
                    for (const change of response.data.data || []) this.applyChatChange(change);
                    this.chatSyncCursors[chatId] = response.data.meta.cursor;
                    more = Boolean(response.data.meta.has_more);
                }
                (this.persistChatCache || this.persistChatMessagesCache)?.call(this);
            } catch (error) {
                if ([403, 404].includes(Number(error?.response?.status)) && this.chatId === chatId && getUser()?.id === actor) {
                    this.clearChatCache?.(chatId);
                    this.inboxStore.removeChatFromHistory(chatId);
                    this.resetChatState();
                }
                throw error;
            } finally { if (running.get(this) === key) running.delete(this); }
        },
        markMessagesAsRead: async function(messageId) {
            const chatId = this.chatId;
            const actor = getUser()?.id;
            const id = messageId || newestVisibleMessage(this.chatMessages);
            if (!chatId || !id || document.visibilityState === 'hidden' || Number(this.chatReadCursors[chatId] || 0) >= id) return false;
            this.chatReadCursors[chatId] = id;
            try {
                await api().messenger().with({ message_id: id, expected_actor_id: actor }).sendTo(`chat/${chatId}/read`);
                if (getUser()?.id === actor) {
                    const newest = Math.max(0, ...this.chatMessages.filter(message => !String(message.id).startsWith('local-')).map(message => Number(message.id)));
                    if (id >= newest && !this.chatMessagesPagination.hasMoreNewer) this.inboxStore.markChatAsRead(chatId);
                    this.inboxStore.scheduleUnreadStateSync(100);
                }
            } catch (error) { delete this.chatReadCursors[chatId]; return false; }
            return true;
        },
    };
}
