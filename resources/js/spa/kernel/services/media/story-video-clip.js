export const STORY_VIDEO_CLIP_SECONDS = 60;

export const isStoryVideoFile = (file) => {
    return Boolean((file?.mime || file?.type || '').startsWith('video/'));
};

export const getStoryVideoClipCandidate = async (file) => {
    if(! isStoryVideoFile(file)) {
        return null;
    }

	// Do not probe/decode a selected video before opening the editor. The server
	// validates the uploaded source and corrects the final clip duration.
	const metadata = { duration_seconds: Number(file?.duration_seconds || 0) };
    const durationSeconds = Math.max(0, Number(metadata.duration_seconds || 0));

    if(durationSeconds <= STORY_VIDEO_CLIP_SECONDS) {
        return {
            requiresTrim: false,
            clipStartSeconds: 0,
            clipDurationSeconds: Math.max(1, Math.ceil(durationSeconds || STORY_VIDEO_CLIP_SECONDS)),
            durationSeconds: durationSeconds,
            metadata: metadata
        };
    }

    return {
        requiresTrim: false,
        durationSeconds: durationSeconds,
        clipStartSeconds: 0,
        clipDurationSeconds: STORY_VIDEO_CLIP_SECONDS,
        metadata: metadata
    };
};

export const storyClipUploadOptions = (clipCandidate = null) => {
    if(! clipCandidate) {
        return {};
    }

    return {
        clip_start_seconds: Math.max(0, Math.floor(Number(clipCandidate.clipStartSeconds || 0))),
        clip_duration_seconds: Math.max(1, Math.min(
            STORY_VIDEO_CLIP_SECONDS,
            Math.ceil(Number(clipCandidate.clipDurationSeconds || STORY_VIDEO_CLIP_SECONDS))
        ))
    };
};

export const formatStoryClipTime = (seconds) => {
    const normalizedSeconds = Math.max(0, Math.floor(Number(seconds || 0)));
    const minutes = Math.floor(normalizedSeconds / 60);
    const remainingSeconds = normalizedSeconds % 60;

    return `${minutes}:${String(remainingSeconds).padStart(2, '0')}`;
};
