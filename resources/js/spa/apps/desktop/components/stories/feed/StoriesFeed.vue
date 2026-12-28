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
                <button v-on:click="createStory" class="block w-full cursor-pointer rounded-2xl px-1 py-1 text-center focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-900" type="button" v-bind:aria-label="$t('labels.new_story')">
                    <div class="relative mx-auto mb-3 size-[80px]">
                        <StoryRailAvatar class="size-full" v-bind:src="userData.avatar_url" v-bind:ring="hasOwnActiveStory ? 'unseen' : undefined" priority></StoryRailAvatar>
                        <span class="absolute -bottom-1 -right-1 z-20 inline-flex size-7 items-center justify-center rounded-full border-2 border-bg-pr bg-lab-pr2 text-bg-pr" aria-hidden="true">
                            <SvgIcon name="create-story-01" type="line" classes="size-4"></SvgIcon>
                        </span>
                    </div>
                    <span class="block truncate text-cap-s font-semibold text-lab-pr">{{ $t('labels.new_story') }}</span>
                </button>
            </swiper-slide>

            <template v-for="item in railItems" v-bind:key="itemKey(item)">
                <swiper-slide v-if="item.type === 'suggestion'" class="w-[96px] shrink-0">
                    <StoryRailSuggestion v-bind:item="item" v-on:followed="handleSuggestionFollowed"></StoryRailSuggestion>
                </swiper-slide>

                <swiper-slide v-else class="w-[96px] shrink-0">
                    <RouterLink v-if="storyCanOpen(item)" v-bind:to="{ name: 'stories_index', params: { story_uuid: item.story_uuid } }" class="block rounded-2xl px-1 py-1 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-900">
                        <div class="relative isolate mx-auto size-[80px] rounded-full" v-bind:class="storyBorderClasses(item)">
                            <StoryRailAvatar class="size-full" v-bind:src="item.user?.avatar_url" v-bind:ring="hasActiveStory(item) ? (item.is_seen ? 'seen' : 'unseen') : undefined"></StoryRailAvatar>
                            <div v-if="isStoryProcessing(item)" class="absolute inset-[3px] z-[2] inline-flex flex-col items-center justify-center rounded-full bg-black/60">
                                <span class="text-cap-l font-semibold leading-none text-white">{{ storyProgressText(item) }}</span>
                                <span class="mt-0.5 max-w-[58px] truncate text-[9px] leading-none text-white/85">{{ storyStageLabel(item) }}</span>
                            </div>
                        </div>
                        <span class="mt-3 block truncate text-center text-cap-s font-semibold text-lab-pr">{{ storyLabel(item) }}</span>
                    </RouterLink>
                    <RouterLink v-else-if="item.user?.username" v-bind:to="{ name: 'profile_index', params: { id: item.user.username } }" class="block rounded-2xl px-1 py-1 text-center text-cap-s font-semibold text-lab-pr">
                        <StoryRailAvatar class="mx-auto size-[80px]" v-bind:src="item.user.avatar_url"></StoryRailAvatar>
                        <span class="mt-3 block truncate">{{ item.user.name || item.user.username }}</span>
                    </RouterLink>
                </swiper-slide>
            </template>

			<swiper-slide v-for="slot in (showSuggestionSkeleton ? 4 : 0)" v-bind:key="`suggestion-skeleton-${slot}`" class="w-[96px] shrink-0" aria-hidden="true">
				<div class="animate-pulse px-1 py-1 text-center" data-testid="story-suggestion-skeleton">
					<div class="mx-auto size-[80px] rounded-full bg-fill-qt"></div>
					<div class="mx-auto mt-3 h-3 w-16 rounded bg-fill-qt"></div>
				</div>
			</swiper-slide>
            <swiper-slide v-if="storiesStore.nextStoryRailOffset !== null" class="w-[96px] shrink-0">
                <button type="button" class="h-[100px] w-full rounded-2xl text-cap-s font-semibold text-lab-pr underline" :disabled="storiesStore.isLoadingMoreStories" @click="loadMoreStories">More stories</button>
            </swiper-slide>
        </swiper-container>
		<div v-if="railRefreshFailed || (storiesStore.storySuggestionsFailed && ! hasSuggestions)" class="px-2 pt-2" role="status">
			<span v-if="railRefreshFailed" class="mr-2 text-cap-s text-lab-sc">Stories may be out of date.</span>
			<button type="button" class="text-cap-s text-lab-sc underline" v-on:click="retrySuggestions">{{ $t('labels.retry') }}</button>
		</div>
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
    import StoryRailAvatar from '@/kernel/vue/components/story/StoryRailAvatar.vue';
    import StoryRailSuggestion from '@/kernel/vue/components/story/StoryRailSuggestion.vue';
    import { nextStoryExpiry, storyHasActiveStory, storyIsExpired } from '@/kernel/helpers/story/rail.js';
    import { canOpenStory } from '@/kernel/helpers/story/can-open-story.js';
    import BRD from '@/kernel/websockets/brd/index.js';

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
            let fallbackTimer = null;
            let realtimeChannel = null;
            let realtimeDebounce = null;
            let realtimeAttachTimer = null;
            const railRefreshFailed = ref(false);

            const userData = computed(() => authStore.userData);
            const hasSuggestions = computed(() => (storiesStore.storyRail || []).some(item => item.type === 'suggestion'));
            const showSuggestionSkeleton = computed(() => config('features.story_discovery.enabled', true)
                && storiesStore.isLoadingSuggestions && !hasSuggestions.value);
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
                    })).filter((item) => ! storyIsExpired(item));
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
                    railRefreshFailed.value = config('features.story_discovery.enabled', true)
                        && Boolean(storiesStore.storyStoriesFailed);
                }
                catch(error) {
                    railRefreshFailed.value = true;
                }
                finally {
                    scheduleStoryExpiry();
                }
            };

            const refreshStoriesOnResume = () => {
                if(document.visibilityState !== 'visible' || Date.now() - lastStoryRefreshAt < 2_000) {
                    return;
                }

                refreshStoriesFeed();
            };

            const retrySuggestions = () => refreshStoriesFeed();
            const loadMoreStories = () => storiesStore.loadMoreStoryRail().catch(() => { railRefreshFailed.value = true; });
            const onRailChanged = () => {
                if(document.visibilityState !== 'visible') return;
                clearTimeout(realtimeDebounce);
                realtimeDebounce = setTimeout(() => refreshStoriesFeed(), 150);
            };
            const attachRealtime = () => {
                if(! realtimeChannel && window.ColibriBRD) {
                    realtimeChannel = window.ColibriBRD.channel(BRD.getChannel('PUBLIC_STORIES'));
                    realtimeChannel.listen('.story.rail.changed', onRailChanged);
                    clearInterval(realtimeAttachTimer);
                    realtimeAttachTimer = null;
                }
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
                attachRealtime();
                if(!realtimeChannel) realtimeAttachTimer = setInterval(attachRealtime, 1_000);
                fallbackTimer = setInterval(() => {
                    attachRealtime();
                    if(document.visibilityState === 'visible') refreshStoriesFeed();
                }, 30_000);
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
                clearInterval(fallbackTimer);
                clearInterval(realtimeAttachTimer);
                clearTimeout(realtimeDebounce);
                realtimeChannel?.stopListening('.story.rail.changed', onRailChanged);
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
                hasSuggestions: hasSuggestions,
                showSuggestionSkeleton: showSuggestionSkeleton,
                storiesStore: storiesStore,
                railRefreshFailed: railRefreshFailed,
                retrySuggestions: retrySuggestions,
                loadMoreStories: loadMoreStories,
                itemKey: (item) => item.type === 'suggestion' ? `suggestion:${item.user?.id}` : `story:${item.story_uuid}`,
                storySwiper: storySwiper,
                canSlidePrevious: canSlidePrevious,
                canSlideNext: canSlideNext,
                hasOwnActiveStory: hasOwnActiveStory,
                isStoryProcessing: isStoryProcessing,
                hasActiveStory: (storyData) => storyHasActiveStory(storyData),
                storyProgressText: (storyData) => isStoryFailed(storyData) ? '!' : `${storyProgress(storyData)}%`,
                storyStageLabel: storyStageLabel,
                storyCanOpen: (storyData) => canOpenStory(storyData) && ! isStoryFailed(storyData),
                storyBorderClasses: (storyData) => {
                    if(isStoryFailed(storyData)) return 'border-2 border-red-500';
                    if(isStoryProcessing(storyData)) return 'border-2 border-brand-900';
                    if(! storyHasActiveStory(storyData)) return 'border-2 border-bord-card';
                    return '';
                },
                storyLabel: (storyData) => isStoryProcessing(storyData) ? storyStageLabel(storyData) : storyData.user?.name,
                createStory: () => storiesEditorStore.openEditor(),
                slideStoriesPrevious: () => storySwiper.value?.swiper?.slidePrev(),
                slideStoriesNext: () => storySwiper.value?.swiper?.slideNext(),
                handleSuggestionFollowed: () => refreshStoriesFeed()
            };
        },
        components: {
            StoryRailAvatar,
            StoryRailSuggestion
        }
    });
</script>
