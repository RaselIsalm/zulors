<template>
    <div class="story-media-stage">
        <StoryMediaLoader v-show="isLoading || hasError" class="absolute inset-0 z-20" v-bind:lqipBase64="previewUrl" v-bind:showSpinner="isLoading && !hasError"></StoryMediaLoader>
        <img
            v-if="showBlurBackdrop"
            v-bind:src="mediaItem.source_url"
            class="story-media-backdrop"
            alt=""
            aria-hidden="true"
        >
        <div v-if="showBlurBackdrop" class="story-media-backdrop-shade"></div>
        <div v-if="hasError" class="absolute inset-0 z-30 flex flex-col items-center justify-center gap-2 bg-black/45 px-6 text-center text-white" role="alert">
            <p class="text-sm">This photo could not be loaded.</p>
            <button type="button" class="rounded-full bg-white px-4 py-2 text-xs font-semibold text-black" v-on:click="retryImage">Retry</button>
        </div>
        <img
            v-bind:key="reloadToken"
            v-show="! isLoading && !hasError"
            v-bind:style="foregroundStyle"
            v-bind:class="foregroundFitClass"
            class="story-media-foreground"
            v-bind:src="mediaItem.source_url"
            v-on:load="onLoaded"
            v-on:error="onError"
            alt=""
        >
    </div>
</template>
<script>
    import { computed, defineComponent, ref, onMounted, onBeforeUnmount, nextTick } from 'vue';
    import { colibriEventBus } from '@/kernel/events/bus/index.js';
    import { queueMetric } from '@/kernel/services/performance/index.js';
    import { elementImageDimensions, shouldUseStoryBlurBackdrop, storyMediaObjectFitClass } from '@/kernel/services/media/story-media-presentation.js';
    
    import StoryMediaLoader from '@D/views/stories/parts/media/StoryMediaLoader.vue';

    export default defineComponent({
        props: {
            frameData: {
                type: Object,
                required: true
            }
        },
        setup: function(props, context) {
            const isLoading = ref(true);
            const hasError = ref(false);
            const reloadToken = ref(0);
            const loadedDimensions = ref({});
            let loadTimer = null;
            const clearLoadTimer = () => { clearTimeout(loadTimer); loadTimer = null; };
            const armLoadTimer = () => {
                clearLoadTimer();
                loadTimer = setTimeout(() => {
                    if(isLoading.value) {
                        queueMetric('story_media_error', 1, { category: 'stories' });
                        isLoading.value = false;
                        hasError.value = true;
                    }
                }, 20_000);
            };
            onMounted(armLoadTimer);
            onBeforeUnmount(clearLoadTimer);
            const mediaItem = computed(() => {
                return props.frameData.media || {};
            });
            const foregroundStyle = computed(() => {
                const transform = props.frameData?.meta?.story_image_transform?.foreground || {};
                return { transform: `translate3d(${Number(transform.translate_x || 0)}px, ${Number(transform.translate_y || 0)}px, 0) scale(${Number(transform.scale || 1)}) rotate(${Number(transform.rotation || 0)}deg)` };
            });

            return {
                mediaItem,
                isLoading: isLoading,
                hasError: hasError,
                reloadToken: reloadToken,
                previewUrl: computed(() => mediaItem.value.lqip_base64 || mediaItem.value.thumbnail_url || ''),
                foregroundFitClass: computed(() => {
                    return storyMediaObjectFitClass(mediaItem.value, loadedDimensions.value);
                }),
                showBlurBackdrop: computed(() => {
                    return shouldUseStoryBlurBackdrop(mediaItem.value, loadedDimensions.value);
                }),
                foregroundStyle: foregroundStyle,
                onLoaded: (event) => {
                    clearLoadTimer();
                    loadedDimensions.value = elementImageDimensions(event.target);
                    hasError.value = false;
                    isLoading.value = false;
                    colibriEventBus.emit('story:media-ready');
                },
                onError: () => {
                    clearLoadTimer();
                    queueMetric('story_media_error', 1, { category: 'stories' });
                    isLoading.value = false;
                    hasError.value = true;
                },
                retryImage: () => {
                    isLoading.value = true;
                    hasError.value = false;
                    reloadToken.value += 1;
                    nextTick(armLoadTimer);
                }
            };
        },
        components: {
            StoryMediaLoader: StoryMediaLoader
        }
    });
</script>
