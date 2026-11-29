<template>
    <div class="story-media-stage">
        <StoryMediaLoader v-if="((isLoading || sourceSwitching) && !hasVisualFrame) || hasError" class="absolute inset-0 z-20" v-bind:lqipBase64="previewUrl" v-bind:showSpinner="isLoading && !hasError"></StoryMediaLoader>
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
            v-bind:class="[(isLoading || sourceSwitching) && !hasVisualFrame ? 'opacity-0' : 'opacity-100', foregroundFitClass]"
            ref="storyVideo"
            webkit-playsinline
            muted
            playsinline
            preload="metadata"
            v-on:loadedmetadata="handleLoadedMetadata"
            v-on:loadeddata="onLoaded"
            v-on:error="onMediaError"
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
    import { frameHasStoryMusic } from '@/kernel/services/media/story-music-playback.js';
    import { createAdaptiveVideoPlaybackController } from '@/kernel/services/media/adaptive-video/playback.js';
    import { buildAdaptiveVideoSource, getDirectPlaybackFallback } from '@/kernel/services/media/adaptive-video/index.js';
    import { revealAfterDecodedFrame } from '@/kernel/services/media/visual-frame.js';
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
            const reloadToken = ref(0);
            const frameData = ref(props.frameData);
            const playerState = inject('playerState');
            const loadedDimensions = ref({});
            let playbackController = null;
            let cancelVisualFrameReveal = () => {};
            let storyPlayEmitted = false;
            const mediaItem = computed(() => {
                return frameData.value.media || {};
            });
            const mediaSourceUrl = computed(() => {
                return mediaItem.value.source_url || mediaItem.value.preview_url || '';
            });
            const hlsUrl = computed(() => {
                const playback = mediaItem.value.metadata?.playback || {};
                return playback.hls_state === 'ready' ? String(playback.hls || '') : '';
            });
            const previewUrl = computed(() => mediaItem.value.lqip_base64 || mediaItem.value.thumbnail_url || '');
            const errorMessage = computed(() => mediaSourceUrl.value
                ? 'This video could not be played.'
                : 'This video is still being prepared.');

            watch(mediaSourceUrl, (url) => {
                sourceSwitching.value = Boolean(storyVideo.value || previewUrl.value);
                if (!url) {
                    isLoading.value = false;
                    hasError.value = true;
                }
            }, { immediate: true });

            watch(hlsUrl, () => {
                sourceSwitching.value = Boolean(storyVideo.value || previewUrl.value);
            });
            
            onMounted(() => {
                if (hasAttachedMusic() || localStorage.getItem('stories_videos_muted')) {
                    storyVideo.value.muted = true;
                }
                else{
                    storyVideo.value.muted = false;
                }

                watch(() => { return playerState.isPaused; }, () => {
                    pauseToggle();
                });

                colibriEventBus.on('story:unmute', unmuteVideo);

                colibriEventBus.on('story:mute', muteVideo);
                window.addEventListener('zulors:app-pause', handleAppPause);
                window.addEventListener('zulors:app-resume', handleAppResume);

                attachAdaptiveSource();
            });

            onBeforeUnmount(() => {
                colibriEventBus.off('story:unmute', unmuteVideo);
                colibriEventBus.off('story:mute', muteVideo);
                window.removeEventListener('zulors:app-pause', handleAppPause);
                window.removeEventListener('zulors:app-resume', handleAppResume);
                playbackController?.destroy();
                playbackController = null;
                cancelVisualFrameReveal();
            });

            const attachAdaptiveSource = () => {
                if(! hlsUrl.value || ! storyVideo.value) {
                    return;
                }

                playbackController?.destroy();
                playbackController = createAdaptiveVideoPlaybackController(storyVideo.value, {
                    onFatalError: () => {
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
                if(hasAttachedMusic()) {
                    storyVideo.value.muted = true;
                    return;
                }

                storyVideo.value.muted = false;
            }

            const hasAttachedMusic = () => {
                return frameHasStoryMusic(frameData.value);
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
                            videoElement.muted = true;
                            playVideo(videoElement);
                            return;
                        }
                        if(error?.name !== 'AbortError') {
                            isLoading.value = false;
                            hasError.value = true;
                        }
                    });
                }
            }

            const revealForegroundFrame = () => {
                cancelVisualFrameReveal();
                cancelVisualFrameReveal = revealAfterDecodedFrame(storyVideo.value, () => {
                    hasVisualFrame.value = true;
                    isLoading.value = false;
                    sourceSwitching.value = false;
                    hasError.value = false;
                    if(! storyPlayEmitted) {
                        storyPlayEmitted = true;
                        colibriEventBus.emit('story:play');
                    }
                });
            };


            return {
                isLoading: isLoading,
                sourceSwitching: sourceSwitching,
                hasVisualFrame: hasVisualFrame,
                frameData: frameData,
                storyVideo: storyVideo,
                mediaSourceUrl: mediaSourceUrl,
                hlsUrl: hlsUrl,
                previewUrl: previewUrl,
                hasError: hasError,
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
                    revealForegroundFrame();
                    playVideo(storyVideo.value);
                },
                onMediaError: () => {
                    isLoading.value = false;
                    sourceSwitching.value = false;
                    hasError.value = true;
                },
                retryMedia: () => {
                    hasError.value = false;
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
                    });
                }
            }
        },
        components: {
            StoryMediaLoader: StoryMediaLoader
        }
    });
</script>
