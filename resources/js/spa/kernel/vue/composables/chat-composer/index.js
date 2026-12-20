import { nextTick } from 'vue';

const CHAT_COMPOSER_MIN_HEIGHT = 40;
const CHAT_COMPOSER_MAX_HEIGHT = 112;

const resizeChatComposer = function(textarea) {
    if(! textarea) {
        return;
    }

    nextTick(() => {
        textarea.style.height = 'auto';

        const measuredHeight = Math.max(0, Number(textarea.scrollHeight || 0));
        const nextHeight = Math.min(
            CHAT_COMPOSER_MAX_HEIGHT,
            Math.max(CHAT_COMPOSER_MIN_HEIGHT, measuredHeight)
        );

        textarea.style.height = `${nextHeight}px`;
        textarea.style.maxHeight = `${CHAT_COMPOSER_MAX_HEIGHT}px`;
        textarea.style.overflowY = measuredHeight > CHAT_COMPOSER_MAX_HEIGHT ? 'auto' : 'hidden';
    });
};

export {
    CHAT_COMPOSER_MIN_HEIGHT,
    CHAT_COMPOSER_MAX_HEIGHT,
    resizeChatComposer,
};
