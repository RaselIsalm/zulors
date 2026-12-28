// Coalesce identical Reel requests made during route transitions. The request
// key includes the server session and cursor, so independent sessions do not
// share a response or a continuation cursor.
const pending = new Map();

export const reelsRequestKey = (filter = {}, endpoint = 'feed') => {
	const normalized = { ...filter };
	if(Array.isArray(normalized.reels_resume_ids)) {
		normalized.reels_resume_ids = [...normalized.reels_resume_ids].map(String).sort();
	}

	return `reels:${endpoint}:${JSON.stringify(normalized)}`;
};

export const dedupeReelsRequest = (key, request) => {
	if(!key) return request();

	const existing = pending.get(key);
	if(existing) return existing;

	const promise = Promise.resolve().then(request).finally(() => {
		if(pending.get(key) === promise) pending.delete(key);
	});

	pending.set(key, promise);
	return promise;
};

export const clearReelsRequestDedupe = () => pending.clear();
