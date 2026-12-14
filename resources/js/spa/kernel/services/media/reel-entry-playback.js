const START_TIMEOUT_MS = 2000;
const MIN_FRAME_ADVANCE = 0.015;

// A resolved play() or a decoded still frame can precede actual playback.
export function createReelEntryPlayback({
	isCurrent,
	onFirstFrame,
	onStarted,
	onMutedFallback,
	onBlocked,
	timeoutMs = START_TIMEOUT_MS,
}) {
	let attempt = null;
	let retried = false;
	let triedMuted = false;
	let reportedFirstFrame = false;

	const clearAttempt = () => {
		if(! attempt) return;
		clearTimeout(attempt.timer);
		if(attempt.frameId !== null) {
			attempt.video.cancelVideoFrameCallback?.(attempt.frameId);
		}
		attempt = null;
	};

	const isActive = (current) => attempt === current && isCurrent(current.video);

	const observe = (video, mediaTime, decoded = false) => {
		const current = attempt;
		if(! current || current.video !== video || ! isActive(current) || video.seeking) return;

		const advanced = ! video.paused && mediaTime - current.position >= MIN_FRAME_ADVANCE;
		if(! reportedFirstFrame && (decoded || advanced)) {
			reportedFirstFrame = true;
			onFirstFrame();
		}
		if(advanced) {
			clearAttempt();
			onStarted();
		}
	};

	const observeNextFrame = (current) => {
		if(typeof current.video.requestVideoFrameCallback !== 'function') return;
		current.frameId = current.video.requestVideoFrameCallback((_, { mediaTime }) => {
			if(! isActive(current)) return;
			observe(current.video, mediaTime, true);
			if(isActive(current)) observeNextFrame(current);
		});
	};

	const failOrRetry = (current, reason) => {
		if(! isActive(current)) return;
		const { video, beforePlay } = current;
		clearAttempt();

		if(reason === 'NotAllowedError' && ! triedMuted && ! video.muted) {
			triedMuted = true;
			onMutedFallback();
			play(video, beforePlay);
			return;
		}
		if((reason === 'AbortError' || reason === 'no_progress') && ! retried) {
			retried = true;
			if(reason === 'no_progress') video.pause();
			play(video, beforePlay);
			return;
		}
		video.pause();
		onBlocked(reason);
	};

	const armWatchdog = (current) => {
		if(current.timer !== null || current.video.readyState < 2) return;
		current.timer = setTimeout(() => {
			current.timer = null;
			if(! isActive(current) || current.video.readyState < 2) return;
			failOrRetry(current, 'no_progress');
		}, timeoutMs);
	};

	function play(video, beforePlay) {
		if(! isCurrent(video) || video.seeking || video.readyState < 2) return;
		if(attempt?.video === video) {
			armWatchdog(attempt);
			return;
		}
		clearAttempt();
		const current = { video, beforePlay, position: video.currentTime, timer: null, frameId: null };
		attempt = current;
		observeNextFrame(current);
		armWatchdog(current);
		beforePlay();
		video.play().catch(error => failOrRetry(current, error?.name || 'play_rejected'));
	}

	return {
		play,
		observe,
		cancel() {
			clearAttempt();
			retried = false;
			triedMuted = false;
		},
	};
}
