<template>
    <div class="max-w-full">
        <swiper-container slides-per-view="auto" space-between="10" speed="220" mousewheel="true" grab-cursor="true" class="w-full">
            <swiper-slide v-if="userData" class="w-[80px] shrink-0">
                <button v-on:click="createStory" class="group block w-[80px] cursor-pointer rounded-2xl px-1 py-1 text-center focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-900" type="button" v-bind:aria-label="$t('labels.new_story')">
                    <div class="relative mx-auto mb-1 size-[72px] rounded-full bg-fill-qt p-1 shadow-sm transition-transform group-hover:scale-105">
                        <div class="size-full overflow-hidden rounded-full">
                            <img class="size-full object-cover" v-bind:src="userData.avatar_url || $embedder('config.user.default_avatar')" v-on:error="replaceWithDefaultAvatar" alt="" aria-hidden="true" loading="eager" decoding="async" fetchpriority="high">
                        </div>
                        <span class="absolute bottom-0 right-0 inline-flex size-6 items-center justify-center rounded-full border-2 border-bg-pr bg-lab-pr2 text-bg-pr shadow-md">
                            <SvgIcon name="create-story-01" type="line" classes="size-3.5"></SvgIcon>
                        </span>
                    </div>
                    <span class="block truncate text-cap-s font-semibold text-lab-pr">{{ $t('labels.new_story') }}</span>
                </button>
            </swiper-slide>

            <template v-for="item in railItems" v-bind:key="itemKey(item)">
                <swiper-slide v-if="item.type === 'suggestion'" class="w-[88px] shrink-0">
                    <StoryRailSuggestion v-bind:item="item" v-on:followed="handleSuggestionFollowed"></StoryRailSuggestion>
                </swiper-slide>

                <swiper-slide v-else class="w-[80px] shrink-0">
                    <RouterLink v-if="storyCanOpen(item)" v-bind:to="{ name: 'stories_index', params: { story_uuid: item.story_uuid } }" class="block rounded-2xl px-1 py-1 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-900">
                        <div class="relative mx-auto size-[72px] rounded-full border-2 p-[3px]" v-bind:class="storyBorderClasses(item)">
                            <div v-if="! item.is_seen && ! item.is_owner && ! isStoryProcessing(item)" class="absolute inset-0">
                                <img v-bind:src="$asset('assets/avatars/story-avatar-ring.png')" alt="" aria-hidden="true" loading="eager" decoding="async">
                            </div>
                            <div class="size-full overflow-hidden rounded-full">
                                <img class="size-full object-cover bg-fill-pr" v-bind:src="item.user?.avatar_url || $embedder('config.user.default_avatar')" v-on:error="replaceWithDefaultAvatar" v-bind:alt="item.user?.name || ''" loading="eager" decoding="async">
                            </div>
                            <div v-if="isStoryProcessing(item)" class="absolute inset-[3px] inline-flex flex-col items-center justify-center rounded-full bg-black/60">
                                <span class="text-cap-l font-semibold leading-none text-white">{{ storyProgressText(item) }}</span>
                                <span class="mt-0.5 max-w-[62px] truncate text-[9px] leading-none text-white/85">{{ storyStageLabel(item) }}</span>
                            </div>
                        </div>
                        <span class="mt-1 block truncate text-center text-cap-s font-semibold text-lab-pr">{{ storyLabel(item) }}</span>
                    </RouterLink>
                </swiper-slide>
            </template>

            <swiper-slide v-if="! railItems.length" class="w-[88px] shrink-0">
                <RouterLink v-bind:to="{ name: 'explore_people' }" class="group block rounded-2xl px-1 py-1 text-center focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-900">
                    <div class="mx-auto inline-flex size-[72px] items-center justify-center rounded-full border border-dashed border-brand-900/50 bg-brand-900/10 text-brand-900 transition-transform group-hover:scale-105">
                        <SvgIcon name="users-01" type="line" classes="size-7"></SvgIcon>
                    </div>
                    <span class="mt-1 block truncate text-cap-s font-semibold text-lab-pr">{{ $t('labels.find_people') }}</span>
                </RouterLink>
            </swiper-slide>
        </swiper-container>
    </div>
</template>

<script>
    import { computed, defineComponent, onMounted, onUnmounted, watch } from 'vue';
    import { register } from 'swiper/element/bundle';
    import { useStoriesStore } from '@M/store/stories/stories.store.js';
    import { useAuthStore } from '@M/store/auth/auth.store.js';
    import { colibriEventBus } from '@/kernel/events/bus/index.js';
    import StoryRailSuggestion from '@/kernel/vue/components/story/StoryRailSuggestion.vue';

    register();

    export default defineComponent({
        setup: function() {
            const storiesStore = useStoriesStore();
            const authStore = useAuthStore();
            let processingPollTimer = null;

            const userData = computed(() => authStore.userData);
            const railItems = computed(() => {
                if(config('features.story_discovery.enabled', true)) {
                    return storiesStore.storyRail || [];
                }

                return (storiesStore.storiesFeed || []).map((storyData) => ({
                    ...storyData,
                    type: 'story',
                    user: storyData.relations?.user || {}
                }));
            });

            const refreshStoriesFeed = async () => {
                try {
                    if(config('features.story_discovery.enabled', true)) {
                        await storiesStore.fetchStoriesRail();
                    }
                    else {
                        await storiesStore.fetchStoriesFeed();
                    }
                }
                catch(error) {
                    /* Keep the cached rail visible. */
                }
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
                await refreshStoriesFeed();
                if(storiesStore.hasProcessingStories) startProcessingPoll();
            });

            onUnmounted(stopProcessingPoll);

            watch(() => storiesStore.hasProcessingStories, (hasProcessingStories) => {
                if(hasProcessingStories) startProcessingPoll();
                else stopProcessingPoll();
            });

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
                itemKey: (item) => item.type === 'suggestion' ? `suggestion:${item.user?.id}` : `story:${item.story_uuid}`,
                isStoryProcessing: isStoryProcessing,
                storyProgressText: (storyData) => isStoryFailed(storyData) ? '!' : `${storyProgress(storyData)}%`,
                storyStageLabel: storyStageLabel,
                storyCanOpen: (storyData) => storyData.can_open !== false && ! isStoryFailed(storyData),
                storyBorderClasses: (storyData) => {
                    if(isStoryFailed(storyData)) return 'border-red-500';
                    if(isStoryProcessing(storyData)) return 'border-brand-900';
                    return (storyData.is_owner || storyData.is_seen) ? 'border-bord-card' : '';
                },
                storyLabel: (storyData) => isStoryProcessing(storyData) ? storyStageLabel(storyData) : storyData.user?.name,
                createStory: () => colibriEventBus.emit('story:create'),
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
