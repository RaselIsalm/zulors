// A prepared page owns its server session and cursor. Keep it in memory only,
// so expired ad deliveries and cursor snapshots are never restored from disk.
export function createPreparedReelsCache({ ttl = 60_000, limit = 2 } = {}) {
	const pages = new Map();
	let pending = null;
	let timer = null;

	const peek = (key) => {
		const entry = pages.get(key);
		if(!entry) return null;
		if(Date.now() - entry.time >= ttl) {
			pages.delete(key);
			return null;
		}
		return entry.response;
	};

	const cancel = () => {
		clearTimeout(timer);
		timer = null;
		pending?.controller.abort();
		pending = null;
	};

	const request = (key, fetchPage, { speculative = false, defaultSeed = false } = {}) => {
		if(!speculative) {
			clearTimeout(timer);
			timer = null;
		}
		const cached = peek(key);
		if(cached) return Promise.resolve(cached);
		if(pending?.key === key) {
			if(!speculative) pending.speculative = false;
			return pending.promise;
		}
		if(speculative && pending && (!pending.speculative || defaultSeed)) return Promise.resolve(null);
		cancel();
		const controller = new AbortController();
		const entry = { key, controller, speculative, promise: null };
		pending = entry;
		entry.promise = Promise.resolve().then(() => fetchPage(controller.signal)).then(response => {
			if(controller.signal.aborted) return null;
			if(!Array.isArray(response?.data?.data)) throw new Error('Invalid prepared Reels response.');
			pages.delete(key);
			pages.set(key, { response, time: Date.now() });
			while(pages.size > limit) pages.delete(pages.keys().next().value);
			return response;
		}).finally(() => {
			if(pending === entry) pending = null;
		});
		return entry.promise;
	};

	return {
		peek,
		take(key) {
			const response = peek(key);
			pages.delete(key);
			return response;
		},
		request,
		schedule(key, fetchPage) {
			// Home-card warmups should leave an in-flight page available for navigation.
			if(peek(key) || pending) return;
			clearTimeout(timer);
			timer = setTimeout(() => {
				timer = null;
				request(key, fetchPage, { speculative: true }).catch(() => {});
			}, 180);
		},
		clear() {
			cancel();
			pages.clear();
		}
	};
}

export function mergePreparedReels(current, incoming) {
	const seen = new Set();
	return [...current, ...incoming].filter(post => {
		const id = String(post.id);
		if(seen.has(id)) return false;
		seen.add(id);
		return true;
	});
}
