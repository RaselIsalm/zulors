const timelineVideoResumePositions = new Map();
const timelineVideoResumeTtlMs = 15 * 60 * 1000;
const timelineVideoResumeMaxEntries = 40;

const getViewerScope = () => {
	const boot = globalThis.window?.__zulorsBoot;
	return String(boot?.authUserId ?? boot?.serverAuthUserId ?? 'guest');
};

const getResumeKey = (mediaId) => {
	const normalizedMediaId = String(mediaId ?? '').trim();
	return normalizedMediaId ? `${getViewerScope()}:${normalizedMediaId}` : '';
};

export function rememberTimelineVideoPosition(mediaId, currentTime, now = Date.now()) {
	const key = getResumeKey(mediaId);
	const position = Number(currentTime);

	if(!key || !Number.isFinite(position) || position < 0.5) return false;

	timelineVideoResumePositions.delete(key);
	timelineVideoResumePositions.set(key, { position, savedAt: now });

	while(timelineVideoResumePositions.size > timelineVideoResumeMaxEntries) {
		timelineVideoResumePositions.delete(timelineVideoResumePositions.keys().next().value);
	}

	return true;
}

export function getTimelineVideoResumePosition(mediaId, duration = 0, now = Date.now()) {
	const key = getResumeKey(mediaId);
	const entry = key ? timelineVideoResumePositions.get(key) : null;

	if(!entry) return 0;
	if(now - entry.savedAt > timelineVideoResumeTtlMs) {
		timelineVideoResumePositions.delete(key);
		return 0;
	}

	const videoDuration = Number(duration);
	if(Number.isFinite(videoDuration) && videoDuration > 0 && entry.position >= videoDuration - 0.5) {
		timelineVideoResumePositions.delete(key);
		return 0;
	}

	return entry.position;
}

export function clearTimelineVideoResumePosition(mediaId) {
	const key = getResumeKey(mediaId);
	return key ? timelineVideoResumePositions.delete(key) : false;
}
