<template>
    <div
        ref="viewerRef"
        class="story-gesture-viewer inset-0 bg-[#101214] z-50 fixed py-14 2xl:py-24 overflow-y-auto"
        :style="viewerStyle"
        @pointerdown="pointerDown"
        @pointermove="pointerMove"
        @pointerup="pointerUp"
        @pointercancel="pointerCancel"
        @touchstart.passive="onTouchStart"
        @touchmove="onTouchMove"
        @touchend="onTouchEnd"
        @touchcancel="onTouchCancel"
    >
        <div v-if="storyError" class="flex h-full flex-col items-center justify-center gap-4 px-6 text-center text-white" role="alert">
            <p>{{ storyError }}</p>
            <button type="button" class="rounded-full bg-white px-4 py-2 text-black" @click="loadSelectedStory">Retry</button>
            <button type="button" class="underline" @click="closeStories">Close</button>
        </div>
        <div v-if="!stories.length && !storyError" class="absolute inset-0 z-20 flex items-center justify-center bg-black" role="status" aria-label="Loading story">
            <img v-if="selectedPreviewUrl" :src="selectedPreviewUrl" class="absolute inset-0 h-full w-full object-contain" alt="">
            <span class="relative rounded-full bg-black/60 px-4 py-2 text-sm text-white">Loading story…</span>
        </div>
        <span v-if="currentStory" class="fixed top-4 left-4 2xl:top-8 2xl:left-8 text-par-m text-white opacity-80">
            {{ currentStory.relations.user.name }} <span class="opacity-50">({{ currentStory.relations.frames.length }})</span>
        </span>
        <button v-on:click="closeStories" class="fixed top-4 right-4 2xl:top-8 2xl:right-8 text-par-m text-white opacity-60 hover:opacity-100">
            {{ $t('labels.close') }}
        </button>
        <AdStoryCreative v-if="storyAd" ref="activeStoryAd" :ad-data="storyAd" @finish="finishStoryAd" />
        <swiper-container v-show="!storyAd" v-if="!storyError" ref="storiesSwiperElement" v-on:swiperslidechange="handleSlideChange" init="false">
            <swiper-slide v-for="(storyItem, idx) in stories" :class="{ 'is-active-story-slide': activeSlideIndex === idx }" :data-story-group-index="idx" class="w-[360px] h-[640px] 2xl:w-[400px] 2xl:h-[712px] shadow-xl" v-bind:key="storyItem.story_uuid">
                <StoryPlayer 
                    v-if="activeSlideIndex == idx && !storyAd"
                    ref="activeStoryPlayer"
                    v-bind:storyItem="storyItem"
                    :initial-frame-index="pendingInitialFrameIndex"
                    v-on:view="handleStoryView"
                    v-bind:key="storyPlayerKey(storyItem)"
                v-on:finish="handleStoryFinish"></StoryPlayer>
                <StoryCard v-else v-bind:storyItem="storyItem"></StoryCard>
            </swiper-slide>
        </swiper-container>
    </div>
</template>

<script>
    import { computed, defineComponent, onMounted, onUnmounted, ref, nextTick, watch } from 'vue';
    import AdStoryCreative from '@/kernel/vue/components/ads/AdStoryCreative.vue';
    import { useStoryAdSlot } from '@/kernel/services/ads/story-slot.js';
    import { useRoute, useRouter } from 'vue-router';
    import { register  } from 'swiper/element/bundle';
    import { useStoriesStore } from '@D/store/stories/stories.store.js';
    import { colibriEventBus } from '@/kernel/events/bus/index.js';
    import { useStoryViewerGestures } from '@/kernel/vue/composables/stories/use-story-viewer-gestures.js';
    import { queueMetric } from '@/kernel/services/performance/index.js';
    import StoryPlayer from '@D/views/stories/parts/StoryPlayer.vue';
    import StoryCard from '@D/views/stories/parts/StoryCard.vue';
    
    register();

    export default defineComponent({
        props: {
            story_uuid: {
                type: String,
                required: true
            }
        },
        setup: function(props) {
            const storiesStore = useStoriesStore();
            const router = useRouter();
            const route = useRoute();
            const activeSlideIndex = ref(0);
            const storyError = ref('');
            const storiesSwiperElement = ref(null);
            const viewerRef = ref(null);
            const activeStoryPlayer = ref(null);
            const activeStoryAd = ref(null);
            const pendingInitialFrameIndex = ref(0);
            const stories = computed(() => {
                return storiesStore.stories;
            });
            const selectedPreviewUrl = computed(() => (storiesStore.storyRail || []).find(item => item.story_uuid === props.story_uuid)?.preview_url || '');

            var storiesSwiper;
            let processingPollTimer = null;
            const viewerStartedAt = performance.now();
            let firstFrameRecorded = false;
            const onFirstMediaReady = () => {
                if(firstFrameRecorded) return;
                firstFrameRecorded = true;
                queueMetric('story_viewer_first_frame', performance.now() - viewerStartedAt, { category: 'stories' });
            };

            const currentStory = computed(() => {
                return stories.value[activeSlideIndex.value];
            });

            const { storyAd, visitStory, showStoryAd } = useStoryAdSlot();
            watch(() => currentStory.value?.story_uuid, visitStory);
            const finishStoryAd = () => {
                storyAd.value = null;
                pendingInitialFrameIndex.value = 0;
                storiesSwiper?.swiper?.slideNext(window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ? 0 : 260);
            };

            const handleStoryDelete = async (frameId) => {
                if(! currentStory.value) {
                    return;
                }

                await storiesStore.deleteStory(currentStory.value.story_uuid, frameId);

                if(! stories.value.length) {
                    closeStories();
                }
            }

            const storyHasProcessingFrames = (storyItem) => {
                return storyItem?.relations?.frames?.some((frameItem) => {
                    const isProcessing = frameItem.status === 'processing'
                        || frameItem.media?.status === 'processing'
                        || frameItem.media?.metadata?.playback_state === 'processing';

                    return isProcessing && ! ['failed', 'ready'].includes(frameItem.progress?.stage);
                });
            };

            const stopProcessingPoll = () => {
                if(processingPollTimer) {
                    clearInterval(processingPollTimer);
                    processingPollTimer = null;
                }
            };

            const refreshCurrentStory = async () => {
                if(! currentStory.value) {
                    stopProcessingPoll();
                    closeStories();

                    return;
                }

                try {
                    await storiesStore.fetchStory(currentStory.value.story_uuid);
                } catch (error) {
                    stopProcessingPoll();
                    storyError.value = error.message || 'This story is no longer available.';

                    return;
                }

                if(activeSlideIndex.value >= stories.value.length) {
                    activeSlideIndex.value = Math.max(0, stories.value.length - 1);
                }

                if(! stories.value.length) {
                    stopProcessingPoll();
                    storyError.value = 'This story is no longer available.';

                    return;
                }

                if(! stories.value.some(storyHasProcessingFrames)) {
                    stopProcessingPoll();
                }
            };

            const startProcessingPoll = () => {
                if(processingPollTimer) {
                    return;
                }

                processingPollTimer = setInterval(refreshCurrentStory, 3000);
            };

            const loadSelectedStory = async () => {
                storyError.value = '';
                try {
                    await storiesStore.fetchStory(props.story_uuid, { focus: true });
                } catch (error) {
                    storyError.value = error.message || 'This story is no longer available.';

                    return;
                }

                if(stories.value.some(storyHasProcessingFrames)) {
                    startProcessingPoll();
                }

                await nextTick();
                storiesSwiper = storiesSwiperElement.value;
                if(!storiesSwiper) {
                    closeStories();
                    return;
                }

                Object.assign(storiesSwiper, {
                    slidesPerView: 'auto',
                    centeredSlides: true,
                    spaceBetween: 8,
                    allowTouchMove: false,
                    effect: false,
                    speed: 260,
                    keyboard:  {
                        enabled: true,
                        onlyInViewport: true
                    }
                });

                if(storiesSwiper.swiper) {
                    storiesSwiper.swiper.update();
                } else {
                    storiesSwiper.initialize();
                }
                storiesStore.fetchStory(props.story_uuid, { append: true }).catch(() => {});
            };

            onMounted(() => {
                colibriEventBus.on('story:media-ready', onFirstMediaReady);
                colibriEventBus.on('story:delete', handleStoryDelete);
                loadSelectedStory();
            });

            onUnmounted(() => {
                colibriEventBus.off('story:media-ready', onFirstMediaReady);
                colibriEventBus.off('story:delete', handleStoryDelete);
                stopProcessingPoll();
            });

            const closeStories = () => {
                if(route.query.return_to === 'messenger_chat' && route.query.chat_id) {
                    router.replace({
                        name: 'messenger_chat',
                        params: { chat_id: route.query.chat_id },
                    });

                    return;
                }

                const explicitReturnPath = typeof route.query.return_path === 'string' ? route.query.return_path : '';
                if(explicitReturnPath.startsWith('/') && !explicitReturnPath.startsWith('//') && !explicitReturnPath.startsWith('/stories/')) {
                    router.replace(explicitReturnPath);
                    return;
                }

                const previousPath = typeof window !== 'undefined' ? window.history.state?.back : null;
                if(typeof previousPath === 'string' && previousPath.startsWith('/') && !previousPath.startsWith('//') && !previousPath.startsWith('/stories/')) {
                    router.back();
                    return;
                }

                router.push({ name: 'home_index' });
            }

            const navigateToGroup = (storyIndex, frameIndex = 0) => {
                if(storyIndex < 0 || storyIndex >= stories.value.length || !storiesSwiper?.swiper) return false;
                storyAd.value = null;
                pendingInitialFrameIndex.value = frameIndex;
                const speed = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ? 0 : 260;
                storiesSwiper?.swiper?.slideTo(storyIndex, speed);
                return true;
            };

            const navigatePreviousStory = () => {
                if(activeStoryPlayer.value?.playerState?.frameIndex > 0) {
                    activeStoryPlayer.value.showPrevItem();
                    return;
                }

                if(activeSlideIndex.value > 0) {
                    const previousStory = stories.value[activeSlideIndex.value - 1];
                    navigateToGroup(activeSlideIndex.value - 1, Math.max(0, (previousStory?.relations?.frames?.length || 1) - 1));
                }
            };

            const navigateNextStory = () => {
                if(activeStoryPlayer.value?.hasNextItems) {
                    activeStoryPlayer.value.showNextItem();
                    return;
                }

                if(activeSlideIndex.value < stories.value.length - 1) navigateToGroup(activeSlideIndex.value + 1, 0);
                else closeStories();
            };

            const gestures = useStoryViewerGestures({
                viewerRef,
                playerRef: activeStoryPlayer,
                adRef: activeStoryAd,
                getGroupIndex: () => activeSlideIndex.value,
                getGroupCount: () => stories.value.length,
                navigateToGroup,
                navigatePreviousStory,
                navigateNextStory,
                dismiss: closeStories,
            });

            return {
                selectedPreviewUrl,
                loadSelectedStory,
                storyAd, finishStoryAd,
                viewerRef: viewerRef,
                activeStoryPlayer: activeStoryPlayer,
                activeStoryAd: activeStoryAd,
                pendingInitialFrameIndex: pendingInitialFrameIndex,
                ...gestures,
                stories: stories,
                storyError: storyError,
                storiesSwiperElement: storiesSwiperElement,
                currentStory: currentStory,
                activeSlideIndex: activeSlideIndex,
                handleStoryView: (frameId) => {
                    const frameData = currentStory.value.relations.frames.find((frameItem) => {
                        return frameItem.id === frameId;
                    });

                    if(frameData && frameData.activity.is_seen === false) {
                        storiesStore.recordStoryView(currentStory.value.story_uuid, frameId);
                    }
                },
                handleSlideChange: (event) => {
                    if(!event.target?.swiper) return;
                    activeSlideIndex.value = event.target.swiper.activeIndex;
                    nextTick(() => { pendingInitialFrameIndex.value = 0; });

                    router.replace({
                        name: 'stories_index', 
                        params: {
                            story_uuid: currentStory.value.story_uuid
                        },
                        query: route.query
                    });
                },
                slideToStory: (storyIndex) => {
                    navigateToGroup(storyIndex, 0);
                },
                storyPlayerKey: (storyItem) => {
                    const framesKey = storyItem.relations.frames.map((frameItem) => {
                        return `${frameItem.id}:${frameItem.status}:${frameItem.progress?.display || 0}`;
                    }).join('|');

                    return `${storyItem.story_uuid}:${framesKey}`;
                },
                closeStories: closeStories,
                handleStoryFinish: () => {
                    if(activeSlideIndex.value < (stories.value.length - 1)) {
                        if (!showStoryAd()) navigateToGroup(activeSlideIndex.value + 1, 0);
                    }
                    else{
                        closeStories();
                    }
                }
            }
        },
        components: {
            AdStoryCreative,
            StoryPlayer: StoryPlayer,
            StoryCard: StoryCard
        }
    });
</script>

<style scoped>
.story-gesture-viewer {
    overscroll-behavior: contain;
    -webkit-overflow-scrolling: auto;
}
</style>
