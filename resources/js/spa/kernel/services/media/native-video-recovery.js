// A loading MP4 must keep its current HTTP range request long enough to make
// progress. Calling load() every stall tick aborts that request on slow links.
export function createNativeVideoRecoveryGuard(now = () => (
	typeof performance !== 'undefined' ? performance.now() : Date.now()
)) {
	let lastProgressAt = now();
	let lastProgress = '';

	return {
		reset() {
			lastProgressAt = now();
			lastProgress = '';
		},
		shouldWait(video, slow = false) {
			if(!video || video.error || video.networkState !== 2) return false;
			const ranges = video.buffered;
			const end = ranges?.length ? ranges.end(ranges.length - 1) : 0;
			const progress = `${video.readyState}:${end}:${video.currentTime || 0}`;
			if(progress !== lastProgress) {
				lastProgress = progress;
				lastProgressAt = now();
			}
			return now() - lastProgressAt < (slow ? 30_000 : 15_000);
		}
	};
}
