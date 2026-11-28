/**
 * Reveal a video only after the browser has had a chance to composite a real
 * decoded frame. `loadeddata` only guarantees that media data is available;
 * it does not guarantee that a frame has been painted by the compositor.
 */
export function revealAfterDecodedFrame(videoElement, onFrame) {
    if(! videoElement || typeof onFrame !== 'function') {
        return () => {};
    }

    let cancelled = false;
    let animationFrameId = null;
    let videoFrameCallbackId = null;

    const reveal = () => {
        if(cancelled) {
            return;
        }

        // HAVE_CURRENT_DATA (2) is the minimum state in which a visual frame
        // can be presented. Keep the poster visible when a WebView reports an
        // event before it has actually decoded a frame.
        if(Number(videoElement.readyState || 0) >= 2) {
            onFrame();
        }
    };

    if(typeof videoElement.requestVideoFrameCallback === 'function') {
        videoFrameCallbackId = videoElement.requestVideoFrameCallback(() => reveal());
    }
    else if(typeof window !== 'undefined' && typeof window.requestAnimationFrame === 'function') {
        animationFrameId = window.requestAnimationFrame(() => {
            animationFrameId = window.requestAnimationFrame(reveal);
        });
    }
    else {
        reveal();
    }

    return () => {
        cancelled = true;
        if(animationFrameId !== null && typeof window !== 'undefined') {
            window.cancelAnimationFrame?.(animationFrameId);
        }
        if(videoFrameCallbackId !== null) {
            videoElement.cancelVideoFrameCallback?.(videoFrameCallbackId);
        }
    };
}
