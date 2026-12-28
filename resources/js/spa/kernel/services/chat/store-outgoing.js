import { OutgoingEngine } from './outgoing-engine.js';
import { messengerDatabase } from './messenger-db.js';
import { createChatClientUid } from '../../helpers/chat/client-uid.js';
import { createOptimisticOutgoingMessage, buildReplySnapshot } from '../../helpers/chat/pending-outgoing-message.js';
import { messageClientUid } from '../../helpers/chat/message-identity.js';
import { colibriSounds } from '../sounds/index.js';

const engines = new WeakMap();

export function outgoingActions(getUser, api) {
    function engine(store) {
        const actorId = getUser()?.id;
        let value = engines.get(store);
        if (value && String(value.actorId) === String(actorId)) return value;
        if (!actorId) throw new Error('Sign in before sending a message.');
        value = new OutgoingEngine({
            database: messengerDatabase, actorId, currentActor: () => getUser()?.id,
            send: async row => {
                const { chat_id, content, parent_id, client_uid, message_type, expected_actor_id } = row;
                const response = await api().messenger().with({ chat_id, content, parent_id, client_uid, message_type, expected_actor_id }).sendTo('send');
                const message = response.data.data;
                if (!message?.id || message.chat_uuid !== chat_id) throw new Error('The server did not confirm this message. It remains saved for retry.');
                return message;
            },
            update: (row, result) => {
                if (result) {
                    if (store.chatId === row.chat_id) store.upsertMessage(result);
                    store.inboxStore.updateChatFromMessage(result, actorId, store.chatId);
                    colibriSounds.chatMessageSent();
                    return;
                }
                if (store.chatId !== row.chat_id) return;
                if (row.stage === 'cancelled') {
                    store.removeOptimisticMediaByUid(row.client_uid); return;
                }
                let message = store.chatMessages.find(item => messageClientUid(item) === row.client_uid);
                if (message && !String(message.id).startsWith('local-')) return;
                if (!message) {
                    message = createOptimisticOutgoingMessage({ chatId: row.chat_id, userData: getUser(), content: row.content,
                        messageType: row.message_type || 'text', parentId: row.parent_id, parentMessage: row.parent_message, clientUid: row.client_uid });
                    store.appendMessage(message);
                }
                // Update the stored proxy rather than the original non-reactive object.
                const stored = store.chatMessages.find(item => messageClientUid(item) === row.client_uid);
                if (stored) stored.meta.local_outgoing = { ...stored.meta.local_outgoing,
                    stage: row.stage, error: row.error, retryable: ['queued', 'failed', 'auth_required'].includes(row.stage),
                    attempts: row.attempts, client_uid: row.client_uid };
            },
        });
        engines.set(store, value);
        return value;
    }
    return {
        restorePendingTextMessages: async function() { return engine(this).restore(); },
        flushPendingTextMessages: async function() { await engine(this).restore(); return engine(this).flush(); },
        retryPendingTextMessage: async function(uid) { return engine(this).retry(uid); },
        cancelPendingTextMessage: async function(uid) { return engine(this).cancel(uid); },
        sendMessage: async function(payload = {}) {
            const chatId = payload.chat_id || this.chatId;
            if (!chatId) throw new Error('Choose a conversation first.');
            const content = String(payload.content || '');
            if (Array.from(content).length > 2200) throw new Error('Messages can contain up to 2200 characters.');
            return engine(this).enqueue({ chat_id: chatId, content, parent_id: payload.parent_id || null,
                parent_message: payload.parent_message ? buildReplySnapshot(payload.parent_message) : null,
                message_type: payload.message_type || 'text', client_uid: payload.client_uid || createChatClientUid() });
        },
    };
}
