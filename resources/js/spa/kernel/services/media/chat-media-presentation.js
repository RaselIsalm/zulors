import { colibriEventBus } from '../../events/bus/index.js';
const DEFAULT_RATIO = 4 / 5;

export function jumpToChatMediaReply(event, messageId) {
    const thread = event.currentTarget.closest('.chat-messages-container')
        || event.currentTarget.closest('[data-chat-message-id]')?.parentElement;
    const message = thread?.querySelector(`[data-chat-message-id="${CSS.escape(String(messageId))}"]`);
    if (!message) { colibriEventBus.emit('messenger-history:reveal', { messageId }); return; }
    message.scrollIntoView({ block: 'center' });
    message.animate?.([{ outline: '2px solid var(--color-brand-900, #4f46e5)' }, { outline: '2px solid transparent' }], 900);
}

const positiveNumber = (value) => {
    const numberValue = Number(value || 0);

    return Number.isFinite(numberValue) && numberValue > 0 ? numberValue : 0;
};

export function chatMediaSourceRatio(media = {}) {
    const metadata = media?.metadata || {};
    const dimensions = metadata.display_dimensions || metadata.dimensions || {};
    const width = positiveNumber(dimensions.width || metadata.width || media.width);
    const height = positiveNumber(dimensions.height || metadata.height || media.height);

    if(width && height) return width / height;

    return positiveNumber(metadata.aspect_ratio || media.aspect_ratio) || DEFAULT_RATIO;
}

export function chatMediaDisplayRatio(media = {}, fallbackRatio = null) {
    const sourceRatio = positiveNumber(fallbackRatio) || chatMediaSourceRatio(media);

    if(sourceRatio <= 0.67) return 9 / 16;
    if(sourceRatio < 0.90) return 4 / 5;
    if(sourceRatio <= 1.10) return 1;
    if(sourceRatio < 1.50) return 4 / 3;

    return 16 / 9;
}

export function chatMediaFrameStyle(media = {}, variant = 'mobile', fallbackRatio = null) {
    const ratio = chatMediaDisplayRatio(media, fallbackRatio);
    const maximumWidth = variant === 'desktop' ? 300 : 240;
    const maximumHeight = variant === 'desktop' ? 420 : 380;
    const ratioBoundWidth = Math.min(maximumWidth, maximumHeight * ratio);

    return {
        aspectRatio: String(ratio),
        width: variant === 'desktop'
            ? `${Math.round(ratioBoundWidth)}px`
            : `min(56vw, ${Math.round(ratioBoundWidth)}px)`,
        maxWidth: '100%',
    };
}

export function chatMediaDurationLabel(media = {}) {
    const metadata = media?.metadata || {};
    const durationValue = metadata.duration;

    if(durationValue && typeof durationValue === 'object') {
        const hours = Math.max(0, Number(durationValue.hours || 0));
        const minutes = Math.max(0, Number(durationValue.minutes || 0));
        const seconds = Math.max(0, Number(durationValue.seconds || 0));
        const total = Math.round((hours * 3600) + (minutes * 60) + seconds);

        return formatDuration(total);
    }

    return formatDuration(Math.round(positiveNumber(metadata.duration_seconds || durationValue)));
}

function formatDuration(totalSeconds) {
    if(! totalSeconds) return '';

    const hours = Math.floor(totalSeconds / 3600);
    const minutes = Math.floor((totalSeconds % 3600) / 60);
    const seconds = totalSeconds % 60;

    if(hours) return `${hours}:${String(minutes).padStart(2, '0')}:${String(seconds).padStart(2, '0')}`;

    return `${minutes}:${String(seconds).padStart(2, '0')}`;
}

