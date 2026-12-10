<template>
    <div ref="frame" class="content-image-frame relative w-full overflow-hidden bg-fill-tr" v-bind:style="frameStyle">
        <ProgressiveImageLoader
            v-bind:key="sponsoredFeed ? imageSource : undefined"
            v-bind:base64Image="base64Image || mediaItem?.lqip_base64"
            v-bind:src="imageSource"
            v-bind:isSensitive="isSensitive"
            v-bind:loading="loading"
            v-bind:fetchPriority="fetchPriority"
            v-bind:alt="alt"
            class="content-image-loader"
            v-bind:class="{ 'bg-transparent': fitToViewport, 'content-image-loader-cover': sponsoredFeed }"
            v-on:load="captureDimensions"
        ></ProgressiveImageLoader>
        <slot></slot>
    </div>
</template>

<script>
    import { computed, defineComponent, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
    import { getImageAspectRatio } from '@/kernel/services/media/image-presentation.js';
    import { campaignFeedImageStyle } from '@/kernel/services/media/ad-presentation.js';
    import ProgressiveImageLoader from '@/kernel/vue/components/media/image/ProgressiveImageLoader.vue';

    export default defineComponent({
        emits: ['load'],
        props: {
            mediaItem: { type: Object, default: () => ({}) },
            src: { type: String, default: '' },
            base64Image: { type: String, default: '' },
            alt: { type: String, default: 'Image' },
            isSensitive: { type: Boolean, default: false },
            loading: { type: String, default: 'lazy' },
            fetchPriority: { type: String, default: 'auto' },
            fitToViewport: { type: Boolean, default: false },
            sponsoredFeed: { type: Boolean, default: false },
        },
        setup(props, context) {
            const frame = ref(null);
            const loadedDimensions = ref(null);
            const bounds = ref({ width: 0, height: 0 });
            let resizeObserver = null;
            let observedContainer = null;
            const imageSource = computed(() => props.src
                || props.mediaItem?.source_url
                || props.mediaItem?.preview_url
                || props.mediaItem?.metadata?.preview_url
                || '');
            const frameStyle = computed(() => {
                if(props.sponsoredFeed) return {
                    position: 'relative',
                    ...campaignFeedImageStyle(props.mediaItem, loadedDimensions.value),
                };
                const ratio = getImageAspectRatio(props.mediaItem, loadedDimensions.value);
                if(! props.fitToViewport) return { position: 'relative', aspectRatio: String(ratio) };

                const width = Number(bounds.value.width || 0);
                const viewportHeight = Number(bounds.value.height || 0);
                const windowHeight = typeof window === 'undefined' ? 740 : window.innerHeight;
                const maxHeight = Math.min(400, Math.max(160, windowHeight * 0.54), viewportHeight || 400);
                if(width <= 0) return {
                    position: 'relative', width: '100%', aspectRatio: String(ratio), maxHeight: 'min(25rem, 54svh)',
                };

                const fittedWidth = Math.min(width, maxHeight * ratio);
                return {
                    position: 'relative',
                    width: `${fittedWidth}px`,
                    height: `${fittedWidth / ratio}px`,
                    aspectRatio: String(ratio),
                    marginInline: 'auto',
                };
            });

            watch(imageSource, () => {
                loadedDimensions.value = null;
            });

            const stopObservingBounds = () => {
                resizeObserver?.disconnect();
                resizeObserver = null;
                observedContainer = null;
                if(typeof window !== 'undefined') window.removeEventListener('resize', refreshBounds);
            };
            const refreshBounds = () => {
                if(! props.fitToViewport || typeof window === 'undefined') return;
                const container = frame.value?.parentElement;
                if(! container) return;
                bounds.value = {
                    width: Math.max(1, container.clientWidth),
                    height: Math.max(160, window.innerHeight - 340),
                };
            };
            const observeBounds = () => {
                stopObservingBounds();
                if(! props.fitToViewport) return;
                refreshBounds();
                observedContainer = frame.value?.parentElement || null;
                if(observedContainer && typeof ResizeObserver !== 'undefined') {
                    resizeObserver = new ResizeObserver(refreshBounds);
                    resizeObserver.observe(observedContainer);
                }
                window.addEventListener('resize', refreshBounds, { passive: true });
            };
            watch(() => props.fitToViewport, () => nextTick(observeBounds));
            onMounted(observeBounds);
            onBeforeUnmount(stopObservingBounds);

            return {
                frame,
                imageSource,
                frameStyle,
                captureDimensions: (event) => {
                    const image = event?.target;
                    if(! image?.naturalWidth || ! image?.naturalHeight) return;

                    loadedDimensions.value = { width: image.naturalWidth, height: image.naturalHeight };
                    context.emit('load', {
                        width: image.naturalWidth,
                        height: image.naturalHeight,
                        event,
                    });
                },
            };
        },
        components: { ProgressiveImageLoader },
    });
</script>

<style scoped>
    .content-image-frame {
        aspect-ratio: 4 / 3;
    }

    .content-image-loader {
        position: absolute;
        inset: 0;
        display: block;
        width: 100%;
        height: 100%;
        min-height: 0;
    }

    .content-image-loader :deep(img) {
        display: block;
        width: 100%;
        height: 100%;
        min-height: 0;
        object-fit: contain;
    }

    .content-image-loader-cover :deep(img) {
        object-fit: cover;
    }
</style>
