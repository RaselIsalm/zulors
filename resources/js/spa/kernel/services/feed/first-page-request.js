function coalesceFirstPageRequest(state, startRequest, options = {}) {
	const replace = Boolean(options.replace);

	if(state.firstPagePromise && !replace) {
		return state.firstPagePromise;
	}

	if(replace) {
		options.abortPrevious?.();
	}

	let requestPromise;
	try {
		requestPromise = Promise.resolve(startRequest());
	}
	catch(error) {
		requestPromise = Promise.reject(error);
	}

	let trackedPromise;
	trackedPromise = requestPromise.finally(() => {
		if(state.firstPagePromise === trackedPromise) {
			state.firstPagePromise = null;
		}
	});

	state.firstPagePromise = trackedPromise;

	return trackedPromise;
}

export { coalesceFirstPageRequest };
