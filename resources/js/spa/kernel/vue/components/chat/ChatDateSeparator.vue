<template>
    <div class="chat-date-separator" aria-live="polite">
        <span class="chat-date-separator__label">{{ label }}</span>
    </div>
</template>

<script>
    import { computed, defineComponent } from 'vue';
    import { formatMessageDateSeparator } from '@/kernel/helpers/chat/message-presentation.js';

    export default defineComponent({
        props: {
            dateValue: {
                type: [String, Number, Date],
                default: null,
            },
        },
        setup(props) {
            return {
                label: computed(() => formatMessageDateSeparator(props.dateValue)),
            };
        },
    });
</script>

<style scoped>
    .chat-date-separator {
        display: flex;
        align-items: center;
        justify-content: center;
        min-height: 2rem;
        padding: 0.75rem 1rem;
        color: var(--color-lab-sc, #6b7280);
        font-size: var(--text-cap-l, 0.75rem);
        line-height: 1.25;
    }

    .chat-date-separator__label {
        display: inline-flex;
        min-height: 1.75rem;
        align-items: center;
        padding: 0.375rem 0.75rem;
        border: 1px solid var(--color-bord-pr, rgba(127, 127, 127, 0.18));
        border-radius: 9999px;
        background: var(--color-fill-fv, rgba(116, 116, 128, 0.04));
        font-weight: 500;
        letter-spacing: 0.04em;
        text-transform: uppercase;
    }
</style>
