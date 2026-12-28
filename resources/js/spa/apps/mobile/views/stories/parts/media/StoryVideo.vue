<template>
    <div class="story-media-stage">
        <StoryMediaLoader v-if="((isLoading || sourceSwitching || slowLoading) && !hasVisualFrame) || hasError" class="absolute inset-0 z-20" v-bind:lqipBase64="previewUrl" v-bind:showSpinner="isLoading && !hasError"></StoryMediaLoader>
        <div v-if="slowLoading && !hasVisualFrame && !hasError" class="absolute inset-x-0 bottom-16 z-30 flex items-center justify-center gap-3 text-sm text-white">
            <span>Video is taking longer to load.</span><button type="button" class="underline" @click="retryMedia">Retry</button>
        </div>
        <div v-if="hasError" class="absolute inset-0 z-30 flex flex-col items-center justify-center gap-2 bg-black/45 px-6 text-center text-white">
            <p class="text-sm">{{ errorMessage }}</p>
            <button type="button" class="rounded-full bg-white px-4 py-2 text-xs font-semibold text-black" v-on:click="retryMedia">Retry</button>
        </div>
        <img
            v-if="showBlurBackdrop && previewUrl"
            v-bind:src="previewUrl"
            class="story-media-backdrop"
            alt=""
            aria-hidden="true"
        >
        <div v-if="showBlurBackdrop && previewUrl" class="story-media-backdrop-shade"></div>
        <video
            v-bind:key="reloadToken"
            v-bind:src="hlsUrl ? null : mediaSourceUrl"
            v-bind:poster="previewUrl"
            v-bind:muted="playerState.isMuted"
            v-bind:class="[(isLoading || sourceSwitching) && !hasVisualFrame ? 'opacity-0' : 'opacity-100', foregroundFitClass]"
            ref="storyVideo"
            webkit-playsinline
            muted
            playsinline
            preload="auto"
            v-on:loadedmetadata="handleLoadedMetadata"
            v-on:loadeddata="onLoaded"
            v-on:timeupdate="onPlaybackProgress"
            v-on:ended="onPlaybackEnded"
            v-on:error="onMediaError"
            v-on:stalled="onMediaStalled"
            v-on:waiting="onMediaStalled"
            v-on:playing="onMediaPlaying"
            class="story-media-foreground"
        >
            <source v-if="! hlsUrl" v-bind:src="mediaSourceUrl" v-bind:type="frameData.media.mime || 'video/mp4'">
        </video>
    </div>
</template>
<script>
    import { computed, defineComponent, ref, inject, onMounted, watch, onBeforeUnmount, nextTick } from 'vue';
    import { colibriEventBus } from '@/kernel/events/bus/index.js';
    import { elementVideoDimensions, shouldUseStoryBlurBackdrop, storyMediaObjectFitClass } from '@/kernel/services/media/story-media-presentation.js';
    import { createAdaptiveVideoPlaybackController } from '@/kernel/services/media/adaptive-video/playback.js';
    import { buildAdaptiveVideoSource, getDirectPlaybackFallback } from '@/kernel/services/media/adaptive-video/index.js';
    import { revealAfterDecodedFrame } from '@/kernel/services/media/visual-frame.js';
    import { storyVideoHlsUrl, storyVideoPlaybackUrl } from '@/kernel/services/media/story-video-readiness.js';
    import { queueMetric } from '@/kernel/services/performance/index.js';
    import StoryMediaLoader from '@M/views/stories/parts/media/StoryMediaLoader.vue';

    export default defineComponent({
        props: {
            frameData: {
                type: Object,
                required: true
            }
        },
        setup: function(props) {
            const storyVideo = ref(null);
            const isLoading = ref(true);
            const sourceSwitching = ref(false);
            const hasVisualFrame = ref(false);
            const hasError = ref(false);
            const slowLoading = ref(false);
            const reloadToken = ref(0);
            const frameData = ref(props.frameData);
            const playerState = inject('playerState');
            const loadedDimensions = ref({});
            let playbackController = null;
            let cancelVisualFrameReveal = () => {};
            let firstFrameTimer = null;
            let storyPlayEmitted = false;
            let stallStartedAt = 0;
            const mediaItem = computed(() => {
                return frameData.value.media || {};
            });
            const mediaSourceUrl = computed(() => {
                return storyVideoPlaybackUrl(mediaItem.value);
            });
            const hlsUrl = computed(() => {
                return storyVideoHlsUrl(mediaItem.value);
            });
            const previewUrl = computed(() => mediaItem.value.lqip_base64 || mediaItem.value.thumbnail_url || '');
            const errorMessage = computed(() => mediaSourceUrl.value
                ? 'This video could not be played.'
                : 'This video is still being prepared.');

            watch(mediaSourceUrl, (url, previousUrl) => {
                sourceSwitching.value = Boolean(storyVideo.value || previewUrl.value);
                if (!url) {
                    isLoading.value = false;
                    hasError.value = true;
                } else if(previousUrl !== url) {
                    isLoading.value = true;
                    slowLoading.value = false;
                    hasError.value = false;
                    hasVisualFrame.value = false;
                    if(storyVideo.value) {
                        nextTick(() => {
                            if(storyVideo.value && !hlsUrl.value) storyVideo.value.load();
                            armFirstFrameTimer();
                        });
                    }
                }
            }, { immediate: true });

            watch(hlsUrl, () => {
                sourceSwitching.value = Boolean(storyVideo.value || previewUrl.value);
                if(storyVideo.value && hlsUrl.value) {
                    nextTick(() => attachAdaptiveSource());
                }
            });

            const clearFirstFrameTimer = () => {
                if(firstFrameTimer) {
                    clearTimeout(firstFrameTimer);
                    firstFrameTimer = null;
                }
            };

            const armFirstFrameTimer = () => {
                if(firstFrameTimer || hasVisualFrame.value || !mediaSourceUrl.value) return;
                firstFrameTimer = setTimeout(() => {
                    firstFrameTimer = null;
                    if(!hasVisualFrame.value) {
                        isLoading.value = false;
                        sourceSwitching.value = false;
                        slowLoading.value = true;
                    }
                }, 15000);
            };
            
            onMounted(() => {
                storyVideo.value.muted = Boolean(playerState.isMuted);

                watch(() => { return playerState.isPaused; }, () => {
                    pauseToggle();
                });

                watch(() => playerState.isMuted, (isMuted) => {
                    if(storyVideo.value) storyVideo.value.muted = Boolean(isMuted);
                });

                colibriEventBus.on('story:unmute', unmuteVideo);

                colibriEventBus.on('story:mute', muteVideo);
                window.addEventListener('zulors:app-pause', handleAppPause);
                window.addEventListener('zulors:app-resume', handleAppResume);

                attachAdaptiveSource();
                armFirstFrameTimer();
            });

            onBeforeUnmount(() => {
                colibriEventBus.off('story:unmute', unmuteVideo);
                colibriEventBus.off('story:mute', muteVideo);
                window.removeEventListener('zulors:app-pause', handleAppPause);
                window.removeEventListener('zulors:app-resume', handleAppResume);
                playbackController?.destroy();
                playbackController = null;
                cancelVisualFrameReveal();
                clearFirstFrameTimer();
            });

            const attachAdaptiveSource = () => {
                if(! hlsUrl.value || ! storyVideo.value) {
                    return;
                }

                playbackController?.destroy();
                playbackController = createAdaptiveVideoPlaybackController(storyVideo.value, {
                    onFatalError: () => {
                        clearFirstFrameTimer();
                        isLoading.value = false;
                        hasError.value = true;
                    }
                });
                playbackController.attach(
                    buildAdaptiveVideoSource({ ...mediaItem.value, source_url: hlsUrl.value }),
                    getDirectPlaybackFallback(mediaItem.value)
                );
            };

            const muteVideo = () => {
                storyVideo.value.muted = true;
            }

            const unmuteVideo = () => {
                storyVideo.value.muted = false;
            }

            const pauseToggle = () => {
                if(playerState.isPaused) {
                    storyVideo.value.pause();
                }
                else{
                    playVideo(storyVideo.value);
                }

            }

            const handleAppPause = () => {
                storyVideo.value?.pause?.();
            };

            const handleAppResume = () => {
                if(! playerState?.isPaused) {
                    playVideo(storyVideo.value);
                }
            };

            const playVideo = (videoElement) => {
                colibriEventBus.emit('media:pause-all');
                const playPromise = videoElement?.play?.();

                if(playPromise?.catch) {
                    playPromise.catch((error) => {
                        if(error?.name === 'NotAllowedError' && videoElement && ! videoElement.muted) {
                            playerState.isMuted = true;
                            videoElement.muted = true;
                            playVideo(videoElement);
                            return;
                        }
                        if(error?.name !== 'AbortError') {
                            clearFirstFrameTimer();
                            isLoading.value = false;
                            hasError.value = true;
                        }
                    });
                }
            }

            const revealForegroundFrame = () => {
                armFirstFrameTimer();
                cancelVisualFrameReveal();
                cancelVisualFrameReveal = revealAfterDecodedFrame(storyVideo.value, () => {
                    hasVisualFrame.value = true;
                    isLoading.value = false;
                    sourceSwitching.value = false;
                    hasError.value = false;
                    slowLoading.value = false;
                    clearFirstFrameTimer();
                    if(! storyPlayEmitted) {
                        storyPlayEmitted = true;
                        colibriEventBus.emit('story:media-ready');
                    }
                });
            };


            return {
                isLoading: isLoading,
                sourceSwitching: sourceSwitching,
                hasVisualFrame: hasVisualFrame,
                playerState: playerState,
                frameData: frameData,
                storyVideo: storyVideo,
                mediaSourceUrl: mediaSourceUrl,
                hlsUrl: hlsUrl,
                previewUrl: previewUrl,
                hasError: hasError,
                slowLoading: slowLoading,
                errorMessage: errorMessage,
                reloadToken: reloadToken,
                foregroundFitClass: computed(() => {
                    return storyMediaObjectFitClass(mediaItem.value, loadedDimensions.value);
                }),
                showBlurBackdrop: computed(() => {
                    return shouldUseStoryBlurBackdrop(mediaItem.value, loadedDimensions.value);
                }),
                handleLoadedMetadata: (event) => {
                    loadedDimensions.value = elementVideoDimensions(event.target);
                },
                onLoaded: () => {
                    hasError.value = false;
                    slowLoading.value = false;
                    revealForegroundFrame();
                    if(!playerState.isPaused) playVideo(storyVideo.value);
                },
                onPlaybackProgress: (event) => colibriEventBus.emit('story:video-progress', {
                    frameId: frameData.value.id,
                    currentTime: event.target.currentTime,
                    duration: event.target.duration
                }),
                onPlaybackEnded: () => colibriEventBus.emit('story:video-ended', frameData.value.id),
                onMediaStalled: () => {
                    if(hasVisualFrame.value && !stallStartedAt) stallStartedAt = performance.now();
                    armFirstFrameTimer();
                },
                onMediaPlaying: () => {
                    if(stallStartedAt) queueMetric('story_video_stall', performance.now() - stallStartedAt, { category: 'stories' });
                    stallStartedAt = 0;
                },
                onMediaError: () => {
                    queueMetric('story_media_error', 1, { category: 'stories' });
                    clearFirstFrameTimer();
                    isLoading.value = false;
                    sourceSwitching.value = false;
                    hasError.value = true;
                },
                retryMedia: () => {
                    clearFirstFrameTimer();
                    hasError.value = false;
                    slowLoading.value = false;
                    isLoading.value = true;
                    hasVisualFrame.value = false;
                    sourceSwitching.value = true;
                    storyPlayEmitted = false;
                    cancelVisualFrameReveal();
                    reloadToken.value += 1;
                    playbackController?.destroy();
                    playbackController = null;
                    nextTick(() => {
                        if (!storyVideo.value || !mediaSourceUrl.value) {
                            isLoading.value = false;
                            hasError.value = true;
                            return;
                        }
                        if(hlsUrl.value) {
                            attachAdaptiveSource();
                        }
                        else {
                            storyVideo.value.load();
                        }
                        armFirstFrameTimer();
                    });
                }
            }
        },
        components: {
            StoryMediaLoader: StoryMediaLoader
        }
    });
</script>
