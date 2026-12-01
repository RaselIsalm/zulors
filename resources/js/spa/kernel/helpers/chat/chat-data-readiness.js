// Inbox rows contain only a chat preview. The conversation view needs the
// detailed chat endpoint before rendering its header and profile links.
export const hasConversationDetails = (chatData, chatId) => Boolean(
    chatData?.chat_id === chatId
    && chatData?.chat_info
    && typeof chatData?.meta?.is_participant === 'boolean'
);
