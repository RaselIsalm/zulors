<template>
    <div class="w-full h-full items-center overflow-hidden relative bg-black">
        <div v-if="!storyData.relations?.frames?.length" class="flex h-full items-center justify-center px-6 text-center text-white">This story is no longer available.</div>
        <div data-story-interactive class="absolute top-0 left-0 right-0 z-10 text-white px-4 pb-6 from-black/60 to-transparent bg-gradient-to-b" style="padding-top: calc(var(--mobile-safe-top, 0px) + 1rem);">
            <template v-if="playerState.isInitialized">
                <StoryPlayback v-bind:storyData="storyData" v-bind:key="storyData.story_uuid"></StoryPlayback>
                <StoryHeader v-on:pause="pauseStory" v-on:play="playStory" v-on:retry-music="retryStoryMusic"></StoryHeader>
            </template>
        </div>
        <template v-if="playerState.isInitialized">
            <div class="story-gesture-surface h-full w-full relative">
                <StoryProcessing v-if="isFrameProcessing" v-bind:frameData="playerState.frameData" v-bind:key="playerState.frameData.id"></StoryProcessing>
                <StoryVideo v-else-if="isVideo" v-bind:frameData="playerState.frameData" v-bind:key="playerState.frameData.id"></StoryVideo>
                <StoryImage v-else v-bind:frameData="playerState.frameData" v-bind:key="playerState.frameData.id"></StoryImage>
            </div>
        </template>

        <ReactionBurst
            v-if="playerState.reactionBurst.visible"
            v-bind:key="playerState.reactionBurst.key"
            v-bind:imageUrl="playerState.reactionBurst.imageUrl"
        ></ReactionBurst>

        <div v-if="playerState.isInitialized && ! isFrameProcessing" data-story-interactive class="absolute bottom-0 left-0 right-0 z-10 text-white pt-8 from-black/60 to-transparent bg-gradient-to-t" style="padding-bottom: calc(var(--mobile-safe-bottom, 0px) + 1rem);">
            <StoryContent></StoryContent>
            <StoryViews v-if="playerState.isOwner"></StoryViews>
            <StoryReply v-else></StoryReply>
        </div>
        
        <StoryModals v-if="playerState.isInitialized"></StoryModals>
    </div>
</template>

<script>
    import { defineComponent, onMounted, ref, provide, reactive, onUnmounted, onBeforeUnmount, computed, watch } from 'vue';
    import { colibriEventBus } from '@/kernel/events/bus/index.js';
    import { createStoryMusicPlayback } from '@/kernel/services/media/story-music-playback.js';
    import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
    
    import StoryProcessing from '@M/views/stories/parts/media/StoryProcessing.vue';
    import StoryVideo from '@M/views/stories/parts/media/StoryVideo.vue';
    import StoryImage from '@M/views/stories/parts/media/StoryImage.vue';
    import StoryViews from '@M/views/stories/parts/footer/StoryViews.vue';
    import StoryContent from '@M/views/stories/parts/footer/StoryContent.vue';
    import StoryReply from '@M/views/stories/parts/footer/StoryReply.vue';
    import StoryPlayback from '@M/views/stories/parts/header/StoryPlayback.vue';
    import StoryHeader from '@M/views/stories/parts/header/StoryHeader.vue';
    import StoryModals from '@M/views/stories/parts/modals/StoryModals.vue';
    import ReactionBurst from '@/kernel/vue/components/reactions/ReactionBurst.vue';
    
    export default defineComponent({
        props: {
            storyItem: {
                type: Object,
                required: true
            },
            initialFrameIndex: {
                type: Number,
                default: 0
            }
        },
        emits: ['finish', 'view'],
        setup: function(props, context) {
            const storyData = ref(props.storyItem);

            const playerState = reactive({
                isInitialized: false,
                frameIndex: 0,
                frameData: null,
                isPaused: false,
                isMuted: typeof localStorage !== 'undefined' && Boolean(localStorage.getItem('stories_videos_muted')),
                musicPlaybackError: false,
                startTime: null,
                storyAuthor: storyData.value.relations.user,
                permissions: storyData.value.permissions,
                isOwner: storyData.value.meta.is_owner,
                animationFrameId: null,
                reactionBurst: {
                    visible: false,
                    key: 0,
                    imageUrl: ''
                }
            });
            const storyMusicPlayback = createStoryMusicPlayback(playerState);
            let reactionBurstTimeout = null;
            let playerUnmounted = false;
            const pauseReasons = new Set();
            let progressRunId = 0;
            let readyFrameId = null;
            const viewedFrameIds = new Set();

            const triggerReactionBurst = (imageUrl = '') => {
                if(reactionBurstTimeout) {
                    clearTimeout(reactionBurstTimeout);
                }

                playerState.reactionBurst = {
                    visible: true,
                    key: Date.now(),
                    imageUrl: imageUrl || ''
                };

                reactionBurstTimeout = setTimeout(() => {
                    playerState.reactionBurst.visible = false;
                    reactionBurstTimeout = null;
                }, 500);
            };

            provide('playerState', playerState);
            provide('triggerReactionBurst', triggerReactionBurst);

            onMounted(() => {
                if(!Array.isArray(storyData.value.relations?.frames) || !storyData.value.relations.frames.length) return;
                // Assign playable state object for each 
                // story item on init.

                storyData.value.relations.frames = storyData.value.relations.frames.map((frameItem) => {
                    frameItem.playable = {
                        playing: false,
                        played: false,
                        progress: isProcessingFrame(frameItem) ? processingFrameProgress(frameItem) : 0,
                        leftDuration: 0,
                        duration: isProcessingFrame(frameItem) ? 1 : frameItem.duration_seconds
                    }

                    return frameItem;
                });

                playerState.frameIndex = Math.max(0, Math.min(props.initialFrameIndex, storyData.value.relations.frames.length - 1));
                playerState.frameData = storyData.value.relations.frames[playerState.frameIndex];
                playerState.frameData.playable.playing = true;

                playerState.isInitialized = true;

                colibriEventBus.on('story:media-ready', handleMediaReady);
                colibriEventBus.on('story:video-progress', handleVideoProgress);
                colibriEventBus.on('story:video-ended', handleVideoEnded);
                colibriEventBus.on('story:play', playStory);
                colibriEventBus.on('story:pause', pauseStory);
                document.addEventListener('visibilitychange', handleVisibilityChange);
                window.addEventListener('zulors:app-pause', handleAppPause);
                window.addEventListener('zulors:app-resume', handleAppResume);

                storyMusicPlayback.syncFrame();

                watch(() => playerState.frameData?.id, () => {
                    storyMusicPlayback.syncFrame();
                });

                watch(() => playerState.isPaused, () => {
                    storyMusicPlayback.syncPauseState();
                });

                watch(() => playerState.isMuted, () => {
                    storyMusicPlayback.syncMuteState();
                });
            });

            onBeforeUnmount(() => {
                playerUnmounted = true;
                clearProgressInterval();
                storyMusicPlayback.destroy();

                storyData.value.relations?.frames?.forEach((frame) => {
                    if(frame.creatorViewTimeout) {
                        clearTimeout(frame.creatorViewTimeout);
                        frame.creatorViewTimeout = null;
                    }
                });

                if(reactionBurstTimeout) {
                    clearTimeout(reactionBurstTimeout);
                }
            });

            onUnmounted(() => {
                colibriEventBus.off('story:media-ready', handleMediaReady);
                colibriEventBus.off('story:video-progress', handleVideoProgress);
                colibriEventBus.off('story:video-ended', handleVideoEnded);
                colibriEventBus.off('story:play', playStory);
                colibriEventBus.off('story:pause', pauseStory);
                document.removeEventListener('visibilitychange', handleVisibilityChange);
                window.removeEventListener('zulors:app-pause', handleAppPause);
                window.removeEventListener('zulors:app-resume', handleAppResume);
            });

            const viewStory = () => {
                if(! playerState.isOwner && ! isProcessingFrame(playerState.frameData) && !viewedFrameIds.has(playerState.frameData.id)) {
                    viewedFrameIds.add(playerState.frameData.id);
                    context.emit('view', playerState.frameData.id);
                    startCreatorViewSession(playerState.frameData);
                }
            }

            const completeCreatorViewSession = (frame) => {
                if(! frame.creatorPlaybackReachedThreshold || ! frame.creatorServerWindowPassed
                    || ! frame.creatorSessionToken || frame.creatorQualifiedViewSent) return;

                frame.creatorQualifiedViewSent = true;
                colibriAPI().stories().with({
                    frame_id: frame.id,
                    token: frame.creatorSessionToken
                }).sendTo('views/creator-complete').catch(() => {});
            };

            const startCreatorViewSession = (frame) => {
                if(frame.creatorSessionRequested) return;
                frame.creatorSessionRequested = true;
                colibriAPI().stories().with({ frame_id: frame.id }).sendTo('views/creator-start')
                    .then((response) => {
                        frame.creatorSessionToken = response.data?.data?.token;
                        if(! frame.creatorSessionToken || playerUnmounted) return;
                        const requiredMs = frame.type === 'video'
                            ? Math.min(5000, Math.max(1, Number(frame.duration_seconds || 5)) * 1000)
                            : 3000;
                        frame.creatorViewTimeout = window.setTimeout(() => {
                            frame.creatorViewTimeout = null;
                            frame.creatorServerWindowPassed = true;
                            completeCreatorViewSession(frame);
                        }, requiredMs);
                    }).catch(() => {});
            };

            const showPrevItem = () => {
                if(playerState.frameIndex <= 0) return false;
                resetPlaybackForFrame();

                /*
                Reset current story item before stepping back
                */

                playerState.frameData.playable = {
                    playing: false,
                    played: false,
                    progress: 0,
                    leftDuration: 0,
                    duration: playerState.frameData.duration_seconds
                }

                playerState.frameIndex -= 1;

                playerState.frameData = storyData.value.relations.frames[playerState.frameIndex];

                /*
                Reset prev story item after stepping back
                */

                playerState.frameData.playable = {
                    playing: true,
                    played: false,
                    progress: 0,
                    leftDuration: 0,
                    duration: playerState.frameData.duration_seconds
                }

                return true;
            }
            
            const showNextItem = () => {
                if(playerState.frameIndex >= storyData.value.relations.frames.length - 1) return false;
                resetPlaybackForFrame();

                playerState.frameData.playable = {
                    playing: false,
                    played: true,
                    progress: 0,
                    leftDuration: 0,
                    duration: playerState.frameData.duration_seconds
                }

                playerState.frameIndex += 1;

                playerState.frameData = storyData.value.relations.frames[playerState.frameIndex];
 
                playerState.frameData.playable.playing = true;

                return true;
            }

            const resetPlaybackForFrame = () => {
                clearProgressInterval();
                readyFrameId = null;
                pauseReasons.clear();
                playerState.isPaused = false;
            };

            const handleStoryFinish = () => {
                if(playerState.frameIndex < (storyData.value.relations.frames.length - 1)) {
                    showNextItem();
                }
                else{
                    pauseStory();
                    context.emit('finish');
                }
            }

            const storyProgress = () => {
                if(playerState.frameData?.type === 'video') return;
                let duration = playerState.frameData.playable.duration;
                
                if (playerState.frameData.playable.leftDuration > 0) {
                    playerState.startTime = Date.now() - (duration - playerState.frameData.playable.leftDuration) * 1000;
                } 
                else {
                    playerState.startTime = Date.now();
                }
                
                const tick = () => {
                    playerState.animationFrameId = null;
                    if(runId !== progressRunId || playerState.isPaused || pauseReasons.size) {
                        clearProgressInterval();
                        return false;
                    }

                    const timePassed = (Date.now() - playerState.startTime) / 1000;

                    const qualifiedThreshold = playerState.frameData.type === 'video'
                        ? Math.min(5, Number(playerState.frameData.duration_seconds || 5))
                        : 3;
                    if(! playerState.isOwner && timePassed >= qualifiedThreshold) {
                        playerState.frameData.creatorPlaybackReachedThreshold = true;
                        completeCreatorViewSession(playerState.frameData);
                    }

                    playerState.frameData.playable.leftDuration = (duration - timePassed);

                    playerState.frameData.playable.progress = Math.min((timePassed / duration) * 100, 100);

                    if (timePassed < duration) {
                        if (playerState.isPaused || pauseReasons.size) {
                            clearProgressInterval();
                            return false;
                        }
                        else{
                            playerState.animationFrameId = requestAnimationFrame(tick);
                        }
                    }
                    else {
                        pauseStory();
                        clearProgressInterval();
                        handleStoryFinish();
                        return false;
                    }
                };

                const runId = ++progressRunId;
                playerState.animationFrameId = requestAnimationFrame(tick);
            };

            const clearProgressInterval = () => {
                progressRunId += 1;
                cancelAnimationFrame(playerState.animationFrameId);
                playerState.animationFrameId = null;
            };

            const playStory = (reason = 'manual') => {
                pauseReasons.delete(reason);
                playerState.isPaused = pauseReasons.size > 0;
                if(!playerState.isPaused && readyFrameId === playerState.frameData?.id) storyProgress();
            }

            const pauseStory = (reason = 'manual') => {
                pauseReasons.add(reason);
                playerState.isPaused = true;
                clearProgressInterval();
            }

            const handleMediaReady = () => {
                readyFrameId = playerState.frameData?.id;
                viewStory();
                if(pauseReasons.size === 0) {
                    playerState.isPaused = false;
                    storyProgress();
                }
            };
            const handleVideoProgress = ({ frameId, currentTime, duration }) => {
                if(frameId !== playerState.frameData?.id || !Number.isFinite(currentTime)) return;
                const length = Number.isFinite(duration) && duration > 0 ? duration : Number(playerState.frameData.duration_seconds || 1);
                playerState.frameData.playable.progress = Math.min(100, currentTime / length * 100);
                playerState.frameData.playable.leftDuration = Math.max(0, length - currentTime);
                if(!playerState.isOwner && currentTime >= Math.min(5, length)) {
                    playerState.frameData.creatorPlaybackReachedThreshold = true;
                    completeCreatorViewSession(playerState.frameData);
                }
            };
            const handleVideoEnded = (frameId) => {
                if(frameId === playerState.frameData?.id) handleStoryFinish();
            };

            const handleVisibilityChange = () => {
                if(document.hidden) pauseStory('document-hidden');
                else playStory('document-hidden');
            };

            const handleAppPause = () => pauseStory('app-background');
            const handleAppResume = () => playStory('app-background');

            const pauseForGesture = (reason) => {
                const shouldResume = !playerState.isPaused;
                pauseReasons.add(reason);
                if(shouldResume) {
                    playerState.isPaused = true;
                    clearProgressInterval();
                }
                return shouldResume;
            };

            const resumeAfterGesture = (reason, shouldResume) => {
                pauseReasons.delete(reason);
                if(shouldResume) playStory(reason);
            }

            const retryStoryMusic = () => {
                storyMusicPlayback.retry();
            };

            const isProcessingFrame = (frameItem) => {
                return frameItem?.status === 'processing'
                    || frameItem?.media?.status === 'processing'
                    || frameItem?.media?.metadata?.playback_state === 'processing';
            };

            const processingFrameProgress = (frameItem) => {
                return Math.max(1, Math.min(100, Number(frameItem?.progress?.display || frameItem?.progress?.overall || 1)));
            };

            return {
                storyData: storyData,
                playerState: playerState,
                showNextItem: showNextItem,
                showPrevItem: showPrevItem,
                pauseStory: pauseStory,
                playStory: playStory,
                pauseForGesture: pauseForGesture,
                resumeAfterGesture: resumeAfterGesture,
                retryStoryMusic: retryStoryMusic,
                hasNextItems: computed(() => {
                    if(playerState.frameIndex < (storyData.value.relations.frames.length - 1)) {
                        return true;
                    }
                    return false;
                }),
                isVideo: computed(() => {
                    if (playerState.frameData.type == 'video') {
                        return true;
                    }

                    return false;
                }),
                isFrameProcessing: computed(() => {
                    return isProcessingFrame(playerState.frameData);
                }),
                hasPrevItems: computed(() => {
                    if(playerState.frameIndex > 0) {
                        return true;
                    }

                    return false;
                })
            }
        },
        components: {
            StoryPlayback: StoryPlayback,
            StoryHeader: StoryHeader,
            StoryProcessing: StoryProcessing,
            StoryVideo: StoryVideo,
            StoryImage: StoryImage,
            StoryViews: StoryViews,
            StoryReply: StoryReply,
            StoryContent: StoryContent,
            StoryModals: StoryModals,
            ReactionBurst: ReactionBurst
        }
    });
</script>

<style scoped>
.story-gesture-surface {
    touch-action: none;
    user-select: none;
    -webkit-user-select: none;
}
</style>
