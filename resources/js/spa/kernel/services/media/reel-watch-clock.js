// Count media time that actually advanced while the Reel was playing. A seek
// or a stalled clock cannot add watch time through wall-clock elapsed time.
export function createReelWatchClock(now = () => performance.now()) {
    let previous = null;

    function resume(video) {
        if (video && !previous) previous = { position: Number(video.currentTime || 0), time: now() };
    }

    function pause() {
        previous = null;
    }

    function sample(video, playing) {
        if (!video || !playing || video.paused || video.seeking) {
            pause();
            return { watchedMs: 0, looped: false };
        }

        const current = { position: Number(video.currentTime || 0), time: now() };
        const last = previous;
        previous = current;
        if (!last) return { watchedMs: 0, looped: false };

        const elapsed = Math.max(0, (current.time - last.time) / 1000);
        const duration = Number(video.duration);
        const looped = Number.isFinite(duration) && duration > 0
            && last.position > duration - Math.max(0.5, elapsed * 2)
            && current.position < Math.max(0.5, elapsed * 2)
            && current.position < last.position;
        const advanced = looped ? duration - last.position + current.position : current.position - last.position;
        const maximum = elapsed * Math.max(1, Number(video.playbackRate || 1)) + 0.1;
        const valid = advanced > 0 && advanced <= maximum;

        return { watchedMs: valid ? Math.min(advanced, elapsed) * 1000 : 0, looped: valid && looped };
    }

    return { resume, pause, sample };
}
