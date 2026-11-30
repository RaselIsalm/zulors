<template>
    <Transition name="chat-quick-emoji">
        <div
            v-if="open"
            v-outside-click="close"
            class="absolute bottom-full z-[70] mb-2"
            :class="placement === 'right' ? 'right-0' : 'left-0'"
            @click.stop
        >
            <div class="chat-quick-emoji-panel">
                <button
                    v-for="emoji in quickEmojis"
                    :key="emoji.symbol"
                    type="button"
                    class="chat-quick-emoji-button"
                    :aria-label="emoji.label"
                    @click.stop="selectEmoji(emoji.symbol)"
                >
                    <span aria-hidden="true">{{ emoji.symbol }}</span>
                </button>
            </div>
        </div>
    </Transition>
</template>

<script>
import { defineComponent } from 'vue';

const quickEmojis = [
    { symbol: '❤️', label: 'Love' },
    { symbol: '😂', label: 'Laugh' },
    { symbol: '😮', label: 'Wow' },
    { symbol: '😢', label: 'Sad' },
    { symbol: '😡', label: 'Angry' },
    { symbol: '👍', label: 'Like' },
];

export default defineComponent({
    props: {
        open: {
            type: Boolean,
            default: false,
        },
        placement: {
            type: String,
            default: 'left',
        },
    },
    emits: ['select', 'close'],
    setup(props, { emit }) {
        return {
            quickEmojis,
            close: () => emit('close'),
            selectEmoji: (symbol) => {
                emit('select', symbol);
                emit('close');
            },
        };
    },
});
</script>

<style scoped>
.chat-quick-emoji-panel {
    display: flex;
    align-items: center;
    gap: 0.15rem;
    width: max-content;
    max-width: calc(100vw - 1.5rem);
    padding: 0.35rem 0.45rem;
    border: 1px solid color-mix(in srgb, var(--color-bord-pr, #d1d5db) 70%, transparent);
    border-radius: 9999px;
    background: color-mix(in srgb, var(--color-bg-pr, #ffffff) 88%, transparent);
    box-shadow: 0 14px 34px rgb(15 23 42 / 16%), 0 2px 8px rgb(15 23 42 / 10%);
    backdrop-filter: blur(18px);
}

.chat-quick-emoji-button {
    display: inline-flex;
    width: 2.25rem;
    height: 2.25rem;
    align-items: center;
    justify-content: center;
    border-radius: 9999px;
    font-size: 1.45rem;
    line-height: 1;
    transition: transform 140ms ease, background-color 140ms ease;
}

.chat-quick-emoji-button:hover {
    background: color-mix(in srgb, var(--color-fill-qt, #e5e7eb) 72%, transparent);
    transform: scale(1.12);
}

.chat-quick-emoji-button:active {
    transform: scale(0.92);
}

.chat-quick-emoji-enter-active,
.chat-quick-emoji-leave-active {
    transition: opacity 140ms ease, transform 140ms ease;
    transform-origin: bottom center;
}

.chat-quick-emoji-enter-from,
.chat-quick-emoji-leave-to {
    opacity: 0;
    transform: translateY(6px) scale(0.94);
}

@media (prefers-reduced-motion: reduce) {
    .chat-quick-emoji-button {
        transition: none;
    }

    .chat-quick-emoji-enter-active,
    .chat-quick-emoji-leave-active {
        transition: none;
    }
}
</style>
