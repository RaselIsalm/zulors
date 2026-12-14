<template>
    <div class="relative max-w-full overflow-hidden py-1">
        <swiper-container
            ref="storySwiper"
            slides-per-view="auto"
            space-between="12"
            speed="220"
            mousewheel="true"
            grab-cursor="true"
            class="w-full"
        >
            <swiper-slide v-if="userData" class="w-[96px] shrink-0">
                <button v-on:click="createStory" class="group block w-full cursor-pointer rounded-2xl px-1 py-1 text-center focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-900" type="button" v-bind:aria-label="$t('labels.new_story')">
                    <div class="relative isolate mx-auto mb-3 size-[80px] rounded-full bg-fill-qt p-1 shadow-sm transition-transform group-hover:scale-105" v-bind:class="{ 'p-[3px]': hasOwnActiveStory }">
                        <span v-if="hasOwnActiveStory" class="story-rgb-ring rounded-full"></span>
                        <div class="relative z-[1] size-full overflow-hidden rounded-full">
                            <img class="size-full object-cover" v-bind:src="userData.avatar_url || $embedder('config.user.default_avatar')" v-on:error="replaceWithDefaultAvatar" alt="" aria-hidden="true" loading="eager" decoding="async" fetchpriority="high">
                        </div>
                        <span class="story-add-badge absolute -bottom-1 -right-1 z-20 inline-flex size-7 items-center justify-center rounded-full border-2 border-bg-pr bg-lab-pr2 text-bg-pr shadow-md">
                            <SvgIcon name="create-story-01" type="line" classes="relative z-[1] size-4"></SvgIcon>
                        </span>
                    </div>
                    <span class="block truncate text-cap-s font-semibold text-lab-pr">{{ $t('labels.new_story') }}</span>
                </button>
            </swiper-slide>

            <swiper-slide v-if="userData" class="w-[96px] shrink-0">
                <RouterLink v-bind:to="{ name: 'explore_people' }" class="group block rounded-2xl px-1 py-1 text-center focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-900">
                    <div class="mx-auto inline-flex size-[80px] items-center justify-center rounded-full border border-dashed border-brand-900/50 bg-brand-900/10 text-brand-900 transition-transform group-hover:scale-105">
                        <SvgIcon name="users-01" type="line" classes="size-7"></SvgIcon>
                    </div>
                    <span class="mt-3 block truncate text-cap-s font-semibold text-lab-pr">{{ $t('labels.find_people') }}</span>
                </RouterLink>
            </swiper-slide>

            <template v-for="item in railItems" v-bind:key="itemKey(item)">
                <swiper-slide v-if="item.type === 'suggestion'" class="w-[96px] shrink-0">
                    <StoryRailSuggestion v-bind:item="item" v-on:followed="handleSuggestionFollowed"></StoryRailSuggestion>
                </swiper-slide>

                <swiper-slide v-else class="w-[96px] shrink-0">
                    <RouterLink v-if="storyCanOpen(item)" v-bind:to="{ name: 'stories_index', params: { story_uuid: item.story_uuid } }" class="block rounded-2xl px-1 py-1 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-900">
                        <div class="relative isolate mx-auto size-[80px] rounded-full p-[3px]" v-bind:class="storyBorderClasses(item)">
                            <span v-if="hasActiveStory(item)" class="story-rgb-ring rounded-full" v-bind:class="{ 'story-rgb-ring--dim': item.is_seen }"></span>
                            <div class="relative z-[1] size-full overflow-hidden rounded-full">
                                <img class="size-full object-cover bg-fill-pr" v-bind:src="item.user?.avatar_url || $embedder('config.user.default_avatar')" v-on:error="replaceWithDefaultAvatar" v-bind:alt="item.user?.name || ''" loading="eager" decoding="async">
                            </div>
                            <div v-if="isStoryProcessing(item)" class="absolute inset-[3px] z-[2] inline-flex flex-col items-center justify-center rounded-full bg-black/60">
                                <span class="text-cap-l font-semibold leading-none text-white">{{ storyProgressText(item) }}</span>
                                <span class="mt-0.5 max-w-[58px] truncate text-[9px] leading-none text-white/85">{{ storyStageLabel(item) }}</span>
                            </div>
                        </div>
                        <span class="mt-3 block truncate text-center text-cap-s font-semibold text-lab-pr">{{ storyLabel(item) }}</span>
                    </RouterLink>
                    <RouterLink v-else-if="item.user?.username" v-bind:to="{ name: 'profile_index', params: { id: item.user.username } }" class="block rounded-2xl px-1 py-1 text-center text-cap-s font-semibold text-lab-pr">
                        <img class="mx-auto size-[80px] rounded-full object-cover" v-bind:src="item.user.avatar_url || $embedder('config.user.default_avatar')" v-bind:alt="item.user.name || ''">
                        <span class="mt-3 block truncate">{{ item.user.name || item.user.username }}</span>
                    </RouterLink>
                </swiper-slide>
            </template>
        </swiper-container>
        <button
            v-if="canSlidePrevious"
            type="button"
            class="absolute left-1 top-10 z-30 inline-flex size-9 items-center justify-center rounded-full bg-bg-pr text-lab-pr shadow-md ring-1 ring-bord-card focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-900"
            aria-label="Previous stories"
            v-on:click="slideStoriesPrevious"
        >
            <SvgIcon name="chevron-left" type="line" classes="size-5"></SvgIcon>
        </button>
        <button
            v-if="canSlideNext"
            type="button"
            class="absolute right-1 top-10 z-30 inline-flex size-9 items-center justify-center rounded-full bg-bg-pr text-lab-pr shadow-md ring-1 ring-bord-card focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-900"
            aria-label="Next stories"
            v-on:click="slideStoriesNext"
        >
            <SvgIcon name="chevron-right" type="line" classes="size-5"></SvgIcon>
        </button>
    </div>
</template>

<script>
    import { computed, defineComponent, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
    import { register } from 'swiper/element/bundle';
    import { useStoriesEditorStore } from '@D/store/stories/editor.store.js';
    import { useStoriesStore } from '@D/store/stories/stories.store.js';
    import { useAuthStore } from '@D/store/auth/auth.store.js';
    import StoryRailSuggestion from '@/kernel/vue/components/story/StoryRailSuggestion.vue';
    import { nextStoryExpiry, storyHasActiveStory, storyIsExpired } from '@/kernel/helpers/story/rail.js';
    import { canOpenStory } from '@/kernel/helpers/story/can-open-story.js';

    register();

    export default defineComponent({
        setup: function() {
            const storiesEditorStore = useStoriesEditorStore();
            const storiesStore = useStoriesStore();
            const authStore = useAuthStore();
            const storySwiper = ref(null);
            const canSlidePrevious = ref(false);
            const canSlideNext = ref(false);
            let attachedSwiper = null;
            let processingPollTimer = null;
            let storyExpiryTimer = null;
            let lastStoryRefreshAt = 0;

            const userData = computed(() => authStore.userData);
            const syncStorySwiper = () => {
                const swiper = storySwiper.value?.swiper;
                if(! swiper) return;

                canSlidePrevious.value = ! swiper.isLocked && ! swiper.isBeginning;
                canSlideNext.value = ! swiper.isLocked && ! swiper.isEnd;
            };

            const attachStorySwiper = () => {
                const swiper = storySwiper.value?.swiper;
                if(! swiper || attachedSwiper === swiper) {
                    syncStorySwiper();
                    return;
                }

                attachedSwiper = swiper;
                swiper.on('slideChange', syncStorySwiper);
                swiper.on('update', syncStorySwiper);
                swiper.on('resize', syncStorySwiper);
                syncStorySwiper();
            };

            const railItems = computed(() => {
                if(! config('features.story_discovery.enabled', true)) {
                    return (storiesStore.storiesFeed || []).map((storyData) => ({
                        ...storyData,
                        type: 'story',
                        user: storyData.relations?.user || {}
                    })).filter((item) => item.type !== 'story' || ! storyIsExpired(item));
                }

                return (storiesStore.storyRail || []).filter((item) => item.type !== 'story' || ! storyIsExpired(item));
            });
            const hasOwnActiveStory = computed(() => railItems.value.some((item) => {
                return item.type === 'story' && item.is_owner && storyHasActiveStory(item);
            }));

            const refreshStoriesFeed = async (options = {}) => {
                lastStoryRefreshAt = Date.now();

                try {
                    if(config('features.story_discovery.enabled', true)) {
                        await storiesStore.fetchStoriesRail(options);
                    }
                    else await storiesStore.fetchStoriesFeed();
                }
                catch(error) {
                    /* Keep the cached rail visible. */
                }
                finally {
                    scheduleStoryExpiry();
                }
            };

            const refreshStoriesOnResume = () => {
                if(document.visibilityState !== 'visible' || Date.now() - lastStoryRefreshAt < 60_000) {
                    return;
                }

                refreshStoriesFeed();
            };

            const stopStoryExpiryTimer = () => {
                if(storyExpiryTimer) {
                    clearTimeout(storyExpiryTimer);
                    storyExpiryTimer = null;
                }
            };

            const scheduleStoryExpiry = () => {
                stopStoryExpiryTimer();

                const expiresAt = nextStoryExpiry(railItems.value);

                if(expiresAt === null) return;

                storyExpiryTimer = setTimeout(() => {
                    refreshStoriesFeed();
                }, Math.max(250, expiresAt - Date.now() + 250));
            };

            const stopProcessingPoll = () => {
                if(processingPollTimer) {
                    clearInterval(processingPollTimer);
                    processingPollTimer = null;
                }
            };

            const startProcessingPoll = () => {
                if(processingPollTimer) return;
                processingPollTimer = setInterval(async () => {
                    await refreshStoriesFeed();
                    if(! storiesStore.hasProcessingStories) stopProcessingPoll();
                }, 3000);
            };

            onMounted(async () => {
                await nextTick();
                attachStorySwiper();
                window.addEventListener('online', refreshStoriesOnResume);
                document.addEventListener('visibilitychange', refreshStoriesOnResume);
                await refreshStoriesFeed({ maxAgeMs: 10000 });
                if(storiesStore.hasProcessingStories) startProcessingPoll();
            });

            onUnmounted(stopProcessingPoll);
            onUnmounted(stopStoryExpiryTimer);
            onUnmounted(() => {
                if(! attachedSwiper) return;
                attachedSwiper.off('slideChange', syncStorySwiper);
                attachedSwiper.off('update', syncStorySwiper);
                attachedSwiper.off('resize', syncStorySwiper);
            });
            onUnmounted(() => {
                window.removeEventListener('online', refreshStoriesOnResume);
                document.removeEventListener('visibilitychange', refreshStoriesOnResume);
            });

            watch(() => storiesStore.hasProcessingStories, (hasProcessingStories) => {
                if(hasProcessingStories) startProcessingPoll();
                else stopProcessingPoll();
            });

            watch(railItems, async () => {
                await nextTick();
                storySwiper.value?.swiper?.update();
                attachStorySwiper();
            }, { deep: true });

            const isStoryProcessing = (storyData) => storyData.status === 'processing';
            const isStoryFailed = (storyData) => storyData.progress?.stage === 'failed';
            const storyProgress = (storyData) => Math.max(1, Math.min(100, Number(storyData.progress?.display || storyData.progress?.overall || storyData.progress?.processing || 1)));
            const storyStageLabel = (storyData) => {
                switch(storyData.progress?.stage) {
                    case 'uploading': return __t('labels.uploading');
                    case 'uploaded': return __t('labels.story_uploaded_waiting');
                    case 'finishing': return __t('labels.story_finishing_video');
                    case 'failed': return __t('labels.story_failed_upload');
                    case 'ready': return __t('labels.story_ready_soon');
                    default: return __t('labels.story_processing_video');
                }
            };

            return {
                userData: userData,
                railItems: railItems,
                storySwiper: storySwiper,
                canSlidePrevious: canSlidePrevious,
                canSlideNext: canSlideNext,
                hasOwnActiveStory: hasOwnActiveStory,
                itemKey: (item) => item.type === 'suggestion' ? `suggestion:${item.user?.id}` : `story:${item.story_uuid}`,
                isStoryProcessing: isStoryProcessing,
                hasActiveStory: (storyData) => storyHasActiveStory(storyData),
                storyProgressText: (storyData) => isStoryFailed(storyData) ? '!' : `${storyProgress(storyData)}%`,
                storyStageLabel: storyStageLabel,
                storyCanOpen: (storyData) => canOpenStory(storyData) && ! isStoryFailed(storyData),
                storyBorderClasses: (storyData) => {
                    if(isStoryFailed(storyData)) return 'border-red-500';
                    if(isStoryProcessing(storyData)) return 'border-2 border-brand-900';
                    if(! storyHasActiveStory(storyData)) return 'border-2 border-bord-card';
                    return '';
                },
                storyLabel: (storyData) => isStoryProcessing(storyData) ? storyStageLabel(storyData) : storyData.user?.name,
                createStory: () => storiesEditorStore.openEditor(),
                slideStoriesPrevious: () => storySwiper.value?.swiper?.slidePrev(),
                slideStoriesNext: () => storySwiper.value?.swiper?.slideNext(),
                handleSuggestionFollowed: async () => await refreshStoriesFeed(),
                replaceWithDefaultAvatar: (event) => {
                    const image = event?.target;
                    const defaultAvatar = embedder('config.user.default_avatar');
                    if(image && defaultAvatar && image.src !== new URL(defaultAvatar, window.location.href).href) image.src = defaultAvatar;
                }
            };
        },
        components: {
            StoryRailSuggestion: StoryRailSuggestion
        }
    });
</script>
