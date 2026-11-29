<template>
    <div
        class="pointer-events-none absolute inset-0 z-30 inline-flex items-center justify-center"
        v-bind:class="{ 'reaction-burst-reduced': reducedMotion }"
    >
        <img
            v-if="imageUrl"
            v-bind:src="imageUrl"
            alt=""
            class="reaction-burst-image"
        >
        <SvgIcon
            v-else
            name="heart-rounded"
            type="line"
            classes="reaction-burst-image text-red-900"
        ></SvgIcon>
    </div>
</template>

<script>
    import { computed, defineComponent } from 'vue';
    import SvgIcon from '@/kernel/vue/components/icons/SvgIcon.vue';

    export default defineComponent({
        props: {
            imageUrl: {
                type: String,
                default: ''
            }
        },
        setup: function() {
            return {
                reducedMotion: computed(() => {
                    return typeof window !== 'undefined'
                        && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
                })
            };
        },
        components: {
            SvgIcon: SvgIcon
        }
    });
</script>

<style scoped>
    .reaction-burst-image {
        width: 6rem;
        height: 6rem;
        object-fit: contain;
        filter: drop-shadow(0 10px 30px rgba(0, 0, 0, 0.35));
        animation: reaction-burst 500ms cubic-bezier(0.22, 0.8, 0.28, 1) both;
    }

    .reaction-burst-reduced .reaction-burst-image {
        animation: none;
        opacity: 1;
        transform: scale(1);
    }

    @keyframes reaction-burst {
        0% {
            opacity: 0;
            transform: scale(0.55);
        }
        22% {
            opacity: 1;
            transform: scale(1.05);
        }
        100% {
            opacity: 0;
            transform: scale(1.38);
        }
    }
</style>
