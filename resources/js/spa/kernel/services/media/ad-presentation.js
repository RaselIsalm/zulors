import { getImageAspectRatio } from './image-presentation.js';
import { normalizeVideoDimensions } from './video-metadata.js';

const campaignFeedAspectStyle = ratio => ({ aspectRatio: String(Math.max(4 / 5, ratio)) });

export function campaignFeedImageStyle(media, dimensions) {
    return campaignFeedAspectStyle(getImageAspectRatio(media, dimensions || media?.metadata?.display_dimensions, 1));
}

export function campaignFeedVideoStyle(metadata, dimensions, posterDimensions) {
    const ratio = normalizeVideoDimensions({ dimensions })?.aspect_ratio
        ?? normalizeVideoDimensions(metadata ?? {})?.aspect_ratio
        ?? normalizeVideoDimensions({ dimensions: posterDimensions })?.aspect_ratio
        ?? 1;
    return campaignFeedAspectStyle(ratio);
}

export function reelsCropStyle(presentation) {
    const crop = presentation?.reels;
    if (!crop?.approved) return {};
    const position = value => Math.max(0, Math.min(100, Number(value) || 0));
    return {
        position: 'absolute', inset: 'auto', left: '50%', top: '50%',
        width: 'min(100cqw, 56.25cqh)', height: 'min(100cqh, 177.777778cqw)',
        transform: 'translate(-50%, -50%)', objectFit: 'cover',
        objectPosition: `${position(crop.x)}% ${position(crop.y)}%`,
    };
}
