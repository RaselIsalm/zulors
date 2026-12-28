import { nextTick, onUnmounted, watch } from 'vue';

const CHAT_COMPOSER_MIN_HEIGHT = 40;
const CHAT_COMPOSER_MAX_HEIGHT = 132;

const resizeChatComposer = function(textarea) {
    if (!textarea) return;

    nextTick(() => {
        if (!textarea.isConnected) return;

        const scrollTop = textarea.scrollTop;
        // Measure synchronously without an animated intermediate height. This
        // also lets deleting text shrink the field back to a single line.
        textarea.style.height = '0px';
        const measuredHeight = textarea.value.length ? textarea.scrollHeight : CHAT_COMPOSER_MIN_HEIGHT;
        const nextHeight = Math.min(
            CHAT_COMPOSER_MAX_HEIGHT,
            Math.max(CHAT_COMPOSER_MIN_HEIGHT, measuredHeight)
        );

        textarea.style.height = `${nextHeight}px`;
        textarea.style.maxHeight = `${CHAT_COMPOSER_MAX_HEIGHT}px`;
        textarea.style.overflowY = measuredHeight > nextHeight ? 'auto' : 'hidden';
        textarea.scrollTop = scrollTop;
    });
};

function useChatComposerSizing(field) {
    let observer;
    // The textarea is recreated when returning from a recorder. Its available
    // width also changes when actions switch to Send or the viewport rotates.
    watch(field, (textarea) => {
        observer?.disconnect();
        if (!textarea) return;
        resizeChatComposer(textarea);
        if (typeof ResizeObserver === 'undefined') return;
        let lastWidth = textarea.getBoundingClientRect().width;
        observer = new ResizeObserver(() => {
            const width = textarea.getBoundingClientRect().width;
            if (width !== lastWidth) {
                lastWidth = width;
                resizeChatComposer(textarea);
            }
        });
        observer.observe(textarea);
    }, { flush: 'post' });
    onUnmounted(() => observer?.disconnect());
}

export {
    CHAT_COMPOSER_MIN_HEIGHT,
    CHAT_COMPOSER_MAX_HEIGHT,
    resizeChatComposer,
    useChatComposerSizing,
};
