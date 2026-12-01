const STORAGE_PREFIX = 'zulors:messenger:text-outbox:v1:viewer:';
const MAX_PENDING_MESSAGES = 100;
const MAX_MESSAGE_AGE = 30 * 24 * 60 * 60 * 1000;

function storageOrNull(storage) {
	try {
		return storage || (typeof window !== 'undefined' ? window.localStorage : null);
	}
	catch(error) {
		return null;
	}
}

function storageKey(viewerId) {
	return viewerId ? `${STORAGE_PREFIX}${String(viewerId)}` : null;
}

function readPendingTextMessages(viewerId, storage) {
	const activeStorage = storageOrNull(storage);
	const key = storageKey(viewerId);
	if(!activeStorage || !key) return [];

	try {
		const values = JSON.parse(activeStorage.getItem(key) || '[]');
		if(!Array.isArray(values)) return [];

		const now = Date.now();
		const validValues = values.filter((item) => {
			return item?.client_uid && item?.chat_id && typeof item.content === 'string'
				&& now - Number(item.queued_at || 0) <= MAX_MESSAGE_AGE;
		});

		if(validValues.length !== values.length) {
			activeStorage.setItem(key, JSON.stringify(validValues));
		}

		return validValues;
	}
	catch(error) {
		return [];
	}
}

function queuePendingTextMessage(viewerId, message, storage) {
	const activeStorage = storageOrNull(storage);
	const key = storageKey(viewerId);
	if(!activeStorage || !key || !message?.client_uid || !message?.chat_id || typeof message.content !== 'string') return false;

	try {
		const values = readPendingTextMessages(viewerId, activeStorage).filter((item) => item.client_uid !== message.client_uid);
		values.push({ ...message, queued_at: Number(message.queued_at || Date.now()) });
		activeStorage.setItem(key, JSON.stringify(values.slice(-MAX_PENDING_MESSAGES)));
		return true;
	}
	catch(error) {
		return false;
	}
}

function removePendingTextMessage(viewerId, clientUid, storage) {
	const activeStorage = storageOrNull(storage);
	const key = storageKey(viewerId);
	if(!activeStorage || !key || !clientUid) return false;

	try {
		const values = readPendingTextMessages(viewerId, activeStorage);
		const nextValues = values.filter((item) => item.client_uid !== clientUid);
		activeStorage.setItem(key, JSON.stringify(nextValues));
		return nextValues.length !== values.length;
	}
	catch(error) {
		return false;
	}
}

function pendingTextMessagesForChat(viewerId, chatId, storage) {
	return readPendingTextMessages(viewerId, storage).filter((item) => String(item.chat_id) === String(chatId));
}

export { queuePendingTextMessage, readPendingTextMessages, removePendingTextMessage, pendingTextMessagesForChat };
