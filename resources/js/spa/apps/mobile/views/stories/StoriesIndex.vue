<template>
    <div class="story-viewport inset-0 bg-black z-50 fixed">
        <div v-if="storyError" class="flex h-full flex-col items-center justify-center gap-4 px-6 text-center text-white" role="alert">
            <p>{{ storyError }}</p>
            <button type="button" class="underline" @click="closeStories">Close</button>
        </div>
        <AdStoryCreative v-if="storyAd" :ad-data="storyAd" @finish="finishStoryAd" />
        <swiper-container v-show="!storyAd" v-else ref="storiesSwiperElement" v-on:swiperslidechange="handleSlideChange" class="h-full w-full" init="false">
            <swiper-slide v-on:click="slideToStory(idx)" v-for="(storyItem, idx) in stories" class="w-full h-full" v-bind:key="storyItem.story_uuid">
                <StoryPlayer v-if="activeSlideIndex == idx && !storyAd"
					v-bind:storyItem="storyItem"
                    v-on:view="handleStoryView"
                    v-bind:key="storyPlayerKey(storyItem)"
                v-on:finish="handleStoryFinish"></StoryPlayer>

				<div v-else class="w-full h-full"></div>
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
    import { useStoriesStore } from '@M/store/stories/stories.store.js';
    import { colibriEventBus } from '@/kernel/events/bus/index.js';

    import StoryPlayer from '@M/views/stories/parts/StoryPlayer.vue';
    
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
            const stories = computed(() => {
                return storiesStore.stories;
            });

            var storiesSwiper;
            let processingPollTimer = null;

            const currentStory = computed(() => {
                return stories.value[activeSlideIndex.value];
            });

            const { storyAd, visitStory, showStoryAd } = useStoryAdSlot();
            watch(() => currentStory.value?.story_uuid, visitStory);
            const finishStoryAd = () => {
                storyAd.value = null;
                storiesSwiper?.swiper?.slideNext();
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

            onMounted(async () => {
                try {
                    await storiesStore.fetchStory(props.story_uuid);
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
                    slidesPerView: 1,
                    centeredSlides: true,
                    spaceBetween: 0,
                    allowTouchMove: true,
                    effect: false,
                    speed: 600,
                    keyboard:  {
                        enabled: true,
                        onlyInViewport: true
                    }
                });

                colibriEventBus.on('story:delete', handleStoryDelete);
				colibriEventBus.on('story:leave', closeStories);
                storiesSwiper.initialize();
            });

            onUnmounted(() => {
                colibriEventBus.off('story:delete', handleStoryDelete);
				colibriEventBus.off('story:leave', closeStories);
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

                router.push({ name: 'home_index' });
            }

            return {
                storyAd, finishStoryAd,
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
                slideToStory: (storyIndex) => {
                    storiesSwiper?.swiper?.slideTo(storyIndex);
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
                        if (!showStoryAd()) storiesSwiper?.swiper?.slideNext();
                    }
                    else{
                        closeStories();
                    }
                },
				handleSlideChange: (event) => {
                    if(event.target?.swiper) activeSlideIndex.value = event.target.swiper.activeIndex;
                }
            }
        },
        components: {
            AdStoryCreative,
            StoryPlayer: StoryPlayer
        }
    });
</script>
