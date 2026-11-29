<template>
    <div class="chat-date-separator" aria-live="polite">
        <span>{{ label }}</span>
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
        font-size: var(--font-cap-l, 0.6875rem);
        font-weight: 600;
        letter-spacing: 0.06em;
        line-height: 1;
        text-transform: uppercase;
    }
</style>
