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
