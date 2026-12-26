import { colibriAPI } from '@/kernel/services/api-client/native/index.js';

const acknowledgedMessageIds = new Set();

const acknowledgeIncomingChatMessage = async (messageData, currentUserId) => {
    const messageId = Number(messageData?.id || 0);
    const chatId = String(messageData?.chat_uuid || '');
    const senderId = Number(messageData?.user_id || messageData?.relations?.user?.id || 0);

    if(!messageId || !chatId || !senderId || senderId === Number(currentUserId || 0)) {
        return false;
    }

    const key = String(currentUserId) + ':' + chatId + ':' + messageId;
    if(acknowledgedMessageIds.has(key)) {
        return false;
    }

    acknowledgedMessageIds.add(key);
    if(acknowledgedMessageIds.size > 300) {
        acknowledgedMessageIds.delete(acknowledgedMessageIds.values().next().value);
    }

    try {
        await colibriAPI().messenger().with({ message_id: messageId, expected_actor_id: currentUserId }).sendTo(`chat/${chatId}/delivered`);
        return true;
    }
    catch(error) {
        acknowledgedMessageIds.delete(key);
        return false;
    }
};

export { acknowledgeIncomingChatMessage };
