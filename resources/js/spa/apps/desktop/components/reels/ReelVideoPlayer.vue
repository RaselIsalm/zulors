<template>
	<div style="container-type:size" class="absolute inset-0 bg-black">

		<template v-if="sourceUrl && canRenderVideo">
			<video
				ref="videoPlayerRef"
				class="relative z-10 size-full object-contain bg-transparent" :style="reelsCropStyle(mediaPresentation)"
				v-bind:class="state.hasVisualFrame ? 'opacity-100' : 'opacity-0'"
				webkit-playsinline
				playsinline
				v-bind:src="nativeVideoUrl || null"
				v-bind:preload="videoPreload"
				v-bind:poster="posterUrl"
				v-bind:muted="state.isMuted"
				v-on:click.stop="handleSurfaceTap"
				v-on:loadedmetadata="handleLoadedMetadata"
				v-on:loadeddata="handleLoadedData"
				v-on:canplay="handleCanPlay"
				v-on:canplaythrough="handleCanPlay"
				v-on:playing="handlePlaying"
				v-on:seeked="handleEntrySeeked"
				v-on:waiting="handleWaiting"
				v-on:stalled="handleWaiting"
				v-on:error="handleNativeError"
				v-on:timeupdate="syncProgress"
				v-on:progress="handlePlaybackBufferProgress"
				loop
			>
				<track v-for="track in captionTracks" v-bind:key="track.language" kind="captions"
					v-bind:src="track.url" v-bind:srclang="track.language" v-bind:label="track.language">
			</video>
		</template>
		<template v-else-if="posterUrl">
			<img v-bind:src="posterUrl" alt="" class="relative z-10 size-full object-contain bg-transparent" :style="reelsCropStyle(mediaPresentation)" v-on:load="handlePosterLoaded">
		</template>
		<template v-else>
			<div class="relative z-10 size-full bg-black" aria-hidden="true"></div>
		</template>

		<img
			v-if="showPosterCover"
			v-bind:src="posterUrl"
			alt=""
			v-bind:fetchpriority="active ? 'high' : 'auto'"
			decoding="async"
			class="pointer-events-none absolute inset-0 z-20 size-full object-contain bg-transparent" :style="reelsCropStyle(mediaPresentation)"
			v-on:load="handlePosterLoaded"
		>

		<div v-if="state.manualPaused && active && ! blocked" class="pointer-events-none absolute inset-0 z-30 inline-flex-center">
			<div class="size-16 rounded-full bg-black/45 inline-flex-center text-white">
				<SvgIcon name="play" type="solid" classes="size-9"></SvgIcon>
			</div>
		</div>

		<div v-if="showBufferIndicator" class="pointer-events-none absolute inset-0 z-30 inline-flex-center">
			<div class="size-14 rounded-full bg-black/45 inline-flex-center text-white">
				<div class="colibri-primary-animation"></div>
			</div>
		</div>

		<div v-if="(state.showEntryPlay || state.showRetry) && active && ! blocked" class="absolute inset-0 z-40 inline-flex-center">
			<button
				type="button"
				v-on:click.stop="state.showEntryPlay ? playEntryManually() : retryPlayback()"
				class="inline-flex items-center gap-2 rounded-full bg-black/75 px-5 py-3 font-semibold text-white shadow-lg"
			>
				<SvgIcon v-if="state.showEntryPlay" name="play" type="solid" classes="size-5"></SvgIcon>
				<SvgIcon v-else name="refresh-cw-04" type="line" classes="size-5"></SvgIcon>
				<span>{{ $t(state.showEntryPlay ? 'labels.play_video' : 'labels.retry_video') }}</span>
			</button>
		</div>

		<div class="absolute left-0 right-0 bottom-0 z-30 h-0.5 bg-white/20">
			<span class="block h-full bg-white" v-bind:style="{ width: `${displayProgress}%` }"></span>
		</div>

		<div v-if="active" class="absolute top-2 right-2 z-30 flex items-center gap-1">
			<button v-if="captionTracks.length && active" type="button"
				class="size-11 rounded-full bg-black/45 text-sm font-semibold text-white hover:bg-white/20"
				v-bind:aria-label="$t('labels.reels_closed_captions')" v-bind:aria-pressed="captionsEnabled"
				v-on:click.stop="captionsEnabled = !captionsEnabled">CC</button>
			<PrimaryIconButton
				v-on:click.stop="toggleMute"
				class="!bg-black/45"
				v-bind:aria-label="$t(state.isMuted ? 'labels.reels_unmute' : 'labels.reels_mute')"
				v-bind:iconName="state.isMuted ? 'volume-x' : 'volume-max'"
				buttonColor="text-white"
				hoverText="hover:text-white"
				hoverBg="hover:bg-white/10"
				iconSize="5"
				iconAreaSize="9"
			></PrimaryIconButton>
		</div>
	</div>
</template>

<script>
import { reelsCropStyle } from '@/kernel/services/media/ad-presentation.js';
	import { computed, defineComponent, nextTick, onMounted, onBeforeUnmount, reactive, ref, watch } from 'vue';
	import Hls from 'hls.js';
	import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
	import { ingestTimelineTelemetryEvents } from '@/kernel/services/events/index.js';
	import { buildAdaptiveVideoSource, getDirectPlaybackFallback, shouldUseHlsJs } from '@/kernel/services/media/adaptive-video/index.js';
	import { resolveReelEntryPosition, takeReelPlaybackHandoff } from '@/kernel/services/media/reel-playback-handoff.js';
	import {
		applyReelPreloadPolicy,
		applyReelStartupQualityPolicy,
		createReelStartupQualityPromoter,
		getReelPreloadPolicy,
		getReelBufferedAheadSeconds,
		getRequiredStartupBufferSeconds,
		getSustainableReelLevelIndex,
		recordReelBandwidth,
		REEL_STALL_INDICATOR_DELAY_MS,
	} from '@/kernel/services/media/reel-preload-policy.js';
	import { buildReelInteractionSignal } from '@/kernel/services/feed-session/reels-session-signals.js';
	import { getNetworkProfileSnapshot, isSlowNetworkProfile, subscribeNetworkProfile } from '@/kernel/services/network/index.js';
	import { createNativeVideoRecoveryGuard } from '@/kernel/services/media/native-video-recovery.js';
	import { createReelWatchClock } from '@/kernel/services/media/reel-watch-clock.js';
	import { createReelEntryPlayback } from '@/kernel/services/media/reel-entry-playback.js';
	import { createReelPlaybackGestureController } from '@/kernel/services/media/reel-playback-gestures.js';
	import { clearReelLifecyclePosition, getReelLifecyclePosition, rememberReelLifecyclePosition, getReelResumePosition, normalizeReelResumePosition, rememberReelResumePosition } from '@/kernel/services/media/reel-resume-state.js';
	import { queueMetric } from '@/kernel/services/performance/index.js';
	import { colibriEventBus } from '@/kernel/events/bus/index.js';
	import { revealAfterDecodedFrame } from '@/kernel/services/media/visual-frame.js';
	import { buildVideoPresentationMetadata } from '@/kernel/services/media/video-metadata.js';

	import PrimaryIconButton from '@D/components/inter-ui/buttons/PrimaryIconButton.vue';
	import SvgIcon from '@/kernel/vue/components/icons/SvgIcon.vue';

	export default defineComponent({
		emits: ['double-tap', 'interaction', 'presentation-metadata', 'handoff-ready', 'playback-ready'],
		methods: { reelsCropStyle },
        props: {
            mediaPresentation: { type: Object, default: null },
			mediaItem: {
				type: Object,
				required: true
			},
			postData: {
				type: Object,
				required: true
			},
			handoff: {
				type: Object,
				default: null
			},
			active: {
				type: Boolean,
				default: false
			},
			isNear: {
				type: Boolean,
				default: false
			},
			distanceFromActive: {
				type: Number,
				default: 0
			},
			isNext: {
				type: Boolean,
				default: false
			},
			activeReady: { type: Boolean, default: true },
			isPrevious: { type: Boolean, default: false },
			blocked: {
				type: Boolean,
				default: false
			},
			feedSessionId: {
				type: String,
				default: ''
			},
			position: {
				type: Number,
				default: 0
			},
			sponsoredAdId: {
				type: Number,
				default: 0
			}
		},
		setup: function(props, context) {
			const videoPlayerRef = ref(null);
			const nativeRecovery = createNativeVideoRecoveryGuard();
			let terminalErrorReason = null;
			const posterMetricStartedAt = performance.now();
			let posterMetricReported = false;
			const state = reactive({
				isMuted: true,
				isLoaded: false,
					isReadyForPlayback: false,
					isPlaying: false,
					isBuffering: false,
					hasStartedPlayback: false,
					startupQualityFallbackApplied: false,
					showBufferIndicator: false,
					showRetry: false,
					showEntryPlay: false,
					hasVisualFrame: false,
					sourceSwitching: false,
					manualPaused: false,
					playRequested: false,
				playbackTime: 0,
				durationSeconds: 0,
				bufferedBar: 0,
				watchMsSinceFlush: 0,
				totalWatchMs: 0,
				lastPlaybackTime: 0,
				loopCount: 0,
				firstFrameMs: 0,
				playbackActivatedAt: 0,
				sessionId: `reel-video-${Date.now()}-${Math.random().toString(36).slice(2)}`,
				presentationSignature: '',
				telemetryTimer: null,
				bufferRecoveryTimer: null,
				bufferingGraceTimer: null,
				networkProfile: getNetworkProfileSnapshot(),
				nativeVideoUrl: '',
				stallCount: 0,
				stallStartedAt: 0,
				retryCount: 0,
				resumePosition: 0,
				lastReportedRendition: '',
				forceMp4Fallback: false,
				lastResumePersistedAt: 0,
				lifecycleSuspended: false,
				// Android WebView blocks autoplay when a remembered unmuted preference
				// is restored. Keep the current reel muted after that rejection until
				// the user explicitly toggles sound.
				autoplayMuted: false
			});

			let hlsInstance = null;
			const startupQualityPromoter = createReelStartupQualityPromoter();
			let configuredSource = null;
			const watchClock = createReelWatchClock();
			let playbackController = null;
			let transferredHlsListeners = [];
			let hlsManifestReady = false;
			let playbackGestureController = null;
			let unsubscribeNetworkProfile = null;
			let sponsoredVideoStarted = false;
			let handoffReported = false;
			let startupBufferTimeout = null;
			let retriedStartupLoad = false;
			let playbackRequestSequence = 0;
			let transferredMediaReady = false;
			let sponsoredThreeSecondView = false;
			let sponsoredCompletedView = false;
			let wasPreviouslyActive = false;
			let cancelVisualFrameReveal = () => {};

			const recordSponsoredEvent = (eventType, payload = {}) => {
				if(! props.sponsoredAdId) {
					return;
				}

				colibriAPI().ads().params({ placement: 'reels' }).with({
					event_type: eventType,
					...payload
				}).sendTo(`event/${props.sponsoredAdId}`).catch(() => {});
			};

			const playbackSource = computed(() => {
				return buildAdaptiveVideoSource(props.mediaItem);
			});

			const sourceUrl = computed(() => {
				return playbackSource.value.url || '';
			});

			const directPlaybackSource = computed(() => getDirectPlaybackFallback(props.mediaItem));

			const posterUrl = computed(() => {
				return props.mediaItem?.thumbnail_url || props.mediaItem?.poster_url || props.mediaItem?.lqip_base64 || '';
			});

			const handlePosterLoaded = () => {
				if(posterMetricReported) {
					return;
				}

				posterMetricReported = true;
				queueMetric('reel_poster_ready', performance.now() - posterMetricStartedAt, { category: 'explore' });
			};

			const captionTracks = computed(() => props.mediaItem?.metadata?.caption_tracks || []);
			const captionsEnabled = ref(false);
			const syncCaptionTracks = () => {
				const tracks = Array.from(videoPlayerRef.value?.textTracks || []).filter((track) => track.kind === 'captions');
				const language = document.documentElement.lang.toLowerCase().split('-')[0];
				const selected = tracks.find((track) => track.language.toLowerCase().split('-')[0] === language) || tracks[0];
				tracks.forEach((track) => {
					track.mode = captionsEnabled.value && track === selected ? 'showing' : 'disabled';
				});
			};
			watch([captionsEnabled, captionTracks, videoPlayerRef], syncCaptionTracks, { flush: 'post' });

			const canRenderVideo = computed(() => {
				return props.active || (props.isNext && shouldWarmPlayback.value) || props.isPrevious;
			});

			let homePlaybackPending = props.handoff?.fromHome
				&& props.handoff.mediaId == props.mediaItem?.id
				&& Date.now() - props.handoff.startedAt < 30000;
			let homeEntry = homePlaybackPending && config('features.reels_home_handoff.enabled', false)
				? { ...props.handoff } : null;
			let homeEntrySource = null;
			let homeEntryMeasured = false;
			const preloadPolicy = computed(() => getReelPreloadPolicy({
				active: props.active,
				isNext: props.isNext,
				activeReady: props.activeReady,
				distanceFromActive: props.distanceFromActive,
				networkProfile: state.networkProfile
			}));

			const shouldWarmPlayback = computed(() => {
				return ! props.blocked && preloadPolicy.value.shouldWarm;
			});

			const shouldAttachPlaybackSource = computed(() => {
				return canRenderVideo.value && !props.blocked && (shouldWarmPlayback.value || props.isPrevious);
			});

			const nativeVideoUrl = computed(() => {
				return state.nativeVideoUrl;
			});

			const videoPreload = computed(() => {
				if(props.active) {
					return homeEntry ? 'auto' : state.networkProfile.activeVideoPreload;
				}

					if (!shouldWarmPlayback.value) return 'none';
					const size = Number(props.mediaItem?.size || 0);
					return preloadPolicy.value.allowMediaLoad && !isSlowNetworkProfile(state.networkProfile)
						&& size > 0 && size <= 12 * 1024 * 1024 ? 'auto' : 'metadata';
				});

				const showBufferIndicator = computed(() => {
					return props.active && state.showBufferIndicator && ! props.blocked && ! state.manualPaused && ! state.showRetry;
				});

				const showPosterCover = computed(() => {
				return Boolean(posterUrl.value)
						&& canRenderVideo.value
						&& ! props.blocked
						&& ! state.hasVisualFrame;
				});

			const displayProgress = computed(() => {
				const durationSeconds = videoDurationSeconds();

				return durationSeconds ? Math.min(100, Math.max(0, (state.playbackTime / durationSeconds) * 100)) : 0;
			});

			const setMuted = () => {
				state.isMuted = state.autoplayMuted || (homeEntry?.muted ?? (localStorage.getItem('videoPlayerMuted') !== '0'));

				if(videoPlayerRef.value) {
					videoPlayerRef.value.muted = state.isMuted;
				}
			};

			const videoDurationSeconds = () => {
				const videoDuration = Number(videoPlayerRef.value?.duration || 0);

				if(Number.isFinite(videoDuration) && videoDuration > 0) {
					return videoDuration;
				}

				const mediaDuration = Number(props.mediaItem.metadata?.duration_seconds || props.mediaItem.metadata?.duration?.seconds || 0);

				return Number.isFinite(mediaDuration) && mediaDuration > 0 ? mediaDuration : 0;
			};

			const hasPlaybackHandoff = () => Boolean(props.handoff && (props.handoff.mediaId || props.handoff.handoffToken));

			const resumePositionForCurrentMedia = () => {
				if(homeEntry) return homeEntry.entryPosition;

				if(hasPlaybackHandoff()) {
					return normalizeReelResumePosition(props.handoff.currentTime);
				}

				return getReelResumePosition(props.mediaItem?.id);
			};

			const persistResumePosition = () => {
				const currentTime = Number(videoPlayerRef.value?.currentTime || state.playbackTime || 0);

				if(currentTime < 30 || ! props.mediaItem?.id) {
					return 0;
				}

				const rememberedPosition = rememberReelResumePosition(props.mediaItem.id, currentTime);
				state.lastResumePersistedAt = Date.now();

				return rememberedPosition;
			};

			const persistLifecyclePosition = () => {
				if(!props.active || !state.hasStartedPlayback) return;
				rememberReelLifecyclePosition(props.mediaItem?.id, videoPlayerRef.value?.currentTime ?? state.playbackTime);
			};

			const restoreLifecyclePosition = () => getReelLifecyclePosition(props.mediaItem?.id);
			const clearLifecyclePosition = () => clearReelLifecyclePosition(props.mediaItem?.id);

			const applyRememberedResumePosition = ({ resetBelowThreshold = false } = {}) => {
				const videoElement = videoPlayerRef.value;
				const resumePosition = Math.max(resumePositionForCurrentMedia(), restoreLifecyclePosition());

				state.resumePosition = resumePosition;

				if(! videoElement) {
					return resumePosition;
				}

				try {
					if(resumePosition > 0.25) {
						const duration = videoDurationSeconds();
						videoElement.currentTime = duration > 0
							? Math.min(resumePosition, Math.max(0, duration - 0.1))
							: resumePosition;
					}
					else if(resetBelowThreshold && Number(videoElement.currentTime || 0) < 30) {
						videoElement.currentTime = 0;
					}
				}
				catch(error) {}

				return resumePosition;
			};

			const bufferedAheadSeconds = () => getReelBufferedAheadSeconds(videoPlayerRef.value);

			const requiredStartupBufferSeconds = () => getRequiredStartupBufferSeconds(
				videoDurationSeconds(),
				videoPlayerRef.value?.currentTime,
				preloadPolicy.value.startupBufferSeconds
			);

			const hlsStartPosition = () => {
				const currentTime = Number(videoPlayerRef.value?.currentTime || state.resumePosition || 0);

				return Number.isFinite(currentTime) && currentTime > 0
					? currentTime
					: -1;
			};

			const startHlsLoad = (startPosition = hlsStartPosition()) => {
				if(! hlsInstance || ! hlsManifestReady) {
					return;
				}

				hlsInstance.startLoad(startPosition);
			};

			const clearBufferRecoveryTimer = () => {
				if(state.bufferRecoveryTimer) {
					clearTimeout(state.bufferRecoveryTimer);
					state.bufferRecoveryTimer = null;
				}
			};

			const stopTelemetryTimer = () => {
				if(state.telemetryTimer) {
					clearInterval(state.telemetryTimer);
					state.telemetryTimer = null;
				}
			};

			const clearBufferingGraceTimer = () => {
				if(state.bufferingGraceTimer) {
					clearTimeout(state.bufferingGraceTimer);
					state.bufferingGraceTimer = null;
				}
			};

			const showBufferingAfterGrace = () => {
				clearBufferingGraceTimer();
				state.bufferingGraceTimer = setTimeout(() => {
					state.bufferingGraceTimer = null;
					state.showBufferIndicator = Boolean(state.isBuffering && props.active && !state.showRetry && !state.showEntryPlay);
				}, REEL_STALL_INDICATOR_DELAY_MS);
			};

			const clearStartupBufferTimeout = () => {
				if(startupBufferTimeout) {
					clearTimeout(startupBufferTimeout);
					startupBufferTimeout = null;
				}
			};

			const chooseSustainableStartupLevel = () => {
				if(! hlsInstance) {
					return -1;
				}

				const bandwidthEstimate = Number(hlsInstance.bandwidthEstimate || preloadPolicy.value.abrEwmaDefaultEstimate || 0);
				const level = getSustainableReelLevelIndex(hlsInstance.levels || [], bandwidthEstimate);
				if(level >= 0 && 'nextAutoLevel' in hlsInstance) {
					hlsInstance.nextAutoLevel = level;
				}

				return level;
			};

			const beginStartupBufferWait = () => {
				if(startupBufferTimeout || state.hasStartedPlayback || (transferredMediaReady && ! homePlaybackPending) || ! props.active) {
					return;
				}

				const waitingForNativeMetadata = homePlaybackPending && ! hlsInstance && Boolean(state.nativeVideoUrl) && ! state.isLoaded;
				startupBufferTimeout = setTimeout(() => {
					startupBufferTimeout = null;
					if(waitingForNativeMetadata && ! state.isLoaded) {
						const video = videoPlayerRef.value;
						if(! video || video.readyState >= 1 || state.hasStartedPlayback || state.manualPaused || state.lifecycleSuspended || props.blocked) return;
						if(retriedStartupLoad) {
							markPlaybackTerminalError();
							return;
						}

						retriedStartupLoad = true;
						video.load();
						beginStartupBufferWait();
						return;
					}

					if(bufferedAheadSeconds() >= requiredStartupBufferSeconds()) {
						handlePlaybackBufferProgress();
						return;
					}

					if(!hlsInstance && nativeRecovery.shouldWait(videoPlayerRef.value, isSlowNetworkProfile(state.networkProfile))) {
						recoverPlayback();
						beginStartupBufferWait();
						return;
					}

					const alreadyAdjusted = state.startupQualityFallbackApplied;
					state.startupQualityFallbackApplied = true;
					if(hlsInstance) {
						chooseSustainableStartupLevel();
						if(!alreadyAdjusted) {
							if(hlsManifestReady && !hlsInstance.loadingEnabled) startHlsLoad();
							beginStartupBufferWait();
							return;
						}
						if(Number(videoPlayerRef.value?.readyState || 0) < 2 && bufferedAheadSeconds() <= 0) {
							if(!applyFallbackSource()) markPlaybackTerminalError('startup_timeout');
							return;
						}
					}
					if(Number(videoPlayerRef.value?.readyState || 0) >= 2) {
						state.isReadyForPlayback = true;
						playVideo();
					}
					else if(!alreadyAdjusted) beginStartupBufferWait();
					else markPlaybackTerminalError('startup_timeout');
				}, waitingForNativeMetadata ? Math.max(4000, state.networkProfile.stallRecoveryDelayMs * 2) : state.startupQualityFallbackApplied ? (isSlowNetworkProfile(state.networkProfile) ? 10_000 : 6_000) : preloadPolicy.value.startupHdWaitMs);
			};

			const recordPlaybackMetric = (metric, value = 1, details = {}) => {
				queueMetric(metric, value, {
					category: 'explore',
					...details
				});
			};

			const markPlaybackTerminalError = (reason = 'playback_error') => {
				terminalErrorReason = reason;
				entryPlayback.cancel();
				state.showEntryPlay = false;
				clearBufferRecoveryTimer();
				clearBufferingGraceTimer();
				state.isBuffering = false;
				state.showBufferIndicator = false;
				state.showRetry = true;
				state.playRequested = false;
				state.isPlaying = false;
				stopTelemetryTimer();
				videoPlayerRef.value?.pause();
				recordPlaybackMetric('media_terminal_error', 1, {
					rendition: hlsInstance ? 'hls' : 'mp4'
				});
			};

			const recordEntryMetric = (metric, value = 1) => {
				recordPlaybackMetric(metric, value, {
					rendition: state.forceMp4Fallback || playbackSource.value.transport !== 'hls' ? 'mp4' : 'hls'
				});
			};

			const entryPlayback = createReelEntryPlayback({
				isCurrent: video => homePlaybackPending && props.active && ! props.blocked && ! state.manualPaused
					&& ! state.lifecycleSuspended && ! state.showEntryPlay && ! state.showRetry
					&& video === videoPlayerRef.value,
				onFirstFrame: () => {
					if(homeEntry) recordEntryMetric('reel_handoff_first_frame', Date.now() - homeEntry.startedAt);
				},
				onStarted: () => {
					state.hasStartedPlayback = true;
					state.hasVisualFrame = true;
					state.sourceSwitching = false;
					state.firstFrameMs ||= Math.max(0, Date.now() - state.playbackActivatedAt);
					clearStartupBufferTimeout();
					if(homeEntry && ! homeEntryMeasured) {
						homeEntryMeasured = true;
						recordEntryMetric('reel_handoff_playing', Date.now() - homeEntry.startedAt);
					}
					handlePlaying();
				},
				onMutedFallback: () => {
					state.autoplayMuted = true;
					setMuted();
				},
				onBlocked: (reason) => {
					if(homeEntry) recordEntryMetric('reel_handoff_play_blocked');
					if(reason === 'no_progress') {
						if(! hlsInstance || ! applyFallbackSource()) markPlaybackTerminalError('no_progress');
						return;
					}

					state.playRequested = false;
					state.isPlaying = false;
					state.isBuffering = false;
					state.showBufferIndicator = false;
					state.showEntryPlay = true;
					clearStartupBufferTimeout();
				},
			});

			const updatePlaybackReadiness = () => {
				const readyState = Number(videoPlayerRef.value?.readyState || 0);
				const hasBufferedAhead = bufferedAheadSeconds() >= requiredStartupBufferSeconds();
				// WebKit may defer decoding a preloaded MediaSource until play().
				// A populated startup buffer is sufficient to request playback.
				const isReady = transferredMediaReady
					|| (readyState >= 1 && hasBufferedAhead)
					|| (readyState >= 2 && (state.startupQualityFallbackApplied || state.hasStartedPlayback || (!hlsInstance && readyState >= 3)));

				state.isReadyForPlayback = isReady;

				return isReady;
			};

			const syncBuffered = () => {
				const videoElement = videoPlayerRef.value;
				const durationSeconds = videoDurationSeconds();

				if(! videoElement || ! durationSeconds || ! videoElement.buffered?.length) {
					state.bufferedBar = 0;
					return;
				}

				state.bufferedBar = Math.min(100, Math.max(0, (videoElement.buffered.end(videoElement.buffered.length - 1) / durationSeconds) * 100));
				updatePlaybackReadiness();
			};

			const handlePlaybackBufferProgress = () => {
				syncBuffered();
				if(updatePlaybackReadiness() && props.active && ! props.blocked && ! state.manualPaused && ! state.isPlaying) {
					nextTick(() => playVideo());
				}
			};

			const syncProgress = () => {
				const videoElement = videoPlayerRef.value;

				if(! videoElement) {
					return;
				}

				const currentTime = videoElement.currentTime || 0;
				const looped = collectWatchTime();

				state.durationSeconds = videoDurationSeconds();
				state.playbackTime = currentTime;
				if(homePlaybackPending && ! state.hasStartedPlayback) entryPlayback.observe(videoElement, currentTime);
				if(props.active && Date.now() - state.lastResumePersistedAt >= 1000) {
					state.lastResumePersistedAt = Date.now();
					persistLifecyclePosition();
					persistResumePosition();
				}
				syncBuffered();
				if(props.sponsoredAdId && props.active && currentTime >= 3 && ! sponsoredThreeSecondView) {
					sponsoredThreeSecondView = true;
					recordSponsoredEvent('three_second_view', { watch_time_seconds: currentTime });
				}
				if(props.sponsoredAdId && props.active && state.durationSeconds > 0 && currentTime / state.durationSeconds >= 0.95 && ! sponsoredCompletedView) {
					sponsoredCompletedView = true;
					recordSponsoredEvent('completed_view', { watch_time_seconds: currentTime, completion_rate: currentTime / state.durationSeconds });
				}

				if(looped) {
					state.loopCount += 1;
					flushVideoTelemetry('video_loop', {
						emitInteraction: true
					});
				}

				state.lastPlaybackTime = currentTime;
					updatePlaybackReadiness();
				};

				const markVisualFrameReady = () => {
					if(homePlaybackPending && ! state.hasStartedPlayback) return;
					cancelVisualFrameReveal();
					cancelVisualFrameReveal = revealAfterDecodedFrame(videoPlayerRef.value, () => {
						state.hasVisualFrame = true;
						state.sourceSwitching = false;
						if(props.active && videoPlayerRef.value && !videoPlayerRef.value.paused) {
							context.emit('playback-ready');
						}
						if(! state.firstFrameMs && state.playbackActivatedAt) {
							state.firstFrameMs = Math.max(0, Date.now() - state.playbackActivatedAt);
						}
					});
				};

				const handleLoadedMetadata = () => {
					syncCaptionTracks();
					state.isLoaded = true;
					updatePresentationMetadata();
					state.durationSeconds = videoDurationSeconds();
					if(state.resumePosition > 0 && videoPlayerRef.value?.readyState >= 1) {
						try {
							videoPlayerRef.value.currentTime = resolveReelEntryPosition(state.resumePosition, state.durationSeconds);
						}
						catch(error) {}
						state.resumePosition = 0;
						clearLifecyclePosition();
					}
					syncProgress();
					updatePlaybackReadiness();
					markVisualFrameReady();
					if(props.active && !homePlaybackPending && !hlsInstance && videoPlayerRef.value?.readyState === 1 && !state.isPlaying) {
						playVideo();
					}
				};

				const handleLoadedData = () => {
					// A startup timeout may precede the first downloaded frame.
					if(videoPlayerRef.value?.readyState >= 2 && !videoPlayerRef.value.error
						&& ['startup_timeout', 'retry_limit', 'no_progress'].includes(terminalErrorReason)) {
						terminalErrorReason = null;
						state.showRetry = false;
						state.retryCount = 0;
					}

					handleLoadedMetadata();
					markVisualFrameReady();

					if(props.handoff && ! handoffReported) {
						handoffReported = true;
						context.emit('handoff-ready', props.mediaItem.id);
					}

					updatePlaybackReadiness();

					if(props.active && ! props.blocked && ! state.manualPaused && ! state.showRetry && ! state.isPlaying) {
						beginStartupBufferWait();
						nextTick(() => {
							playVideo();
						});
					}
				};

				const handleCanPlay = () => {
					handleLoadedData();
				};

			const updatePresentationMetadata = () => {
				const videoElement = videoPlayerRef.value;

				if(! videoElement?.videoWidth || ! videoElement?.videoHeight) {
					return;
				}

				const presentationMetadata = buildVideoPresentationMetadata(
					videoElement.videoWidth,
					videoElement.videoHeight,
					videoElement.duration
				);
				const presentationSignature = [
					presentationMetadata.dimensions?.width || 0,
					presentationMetadata.dimensions?.height || 0,
					presentationMetadata.duration_seconds || 0
				].join(':');

				if(presentationSignature !== state.presentationSignature) {
					state.presentationSignature = presentationSignature;
					context.emit('presentation-metadata', presentationMetadata);
				}
			};

			let creatorStartKey = '';
			const startWatchSession = () => {
				watchClock.resume(videoPlayerRef.value);
				const currentKey = `${props.postData?.id}:${state.sessionId}`;
				if(props.postData?.id && props.mediaItem?.id && creatorStartKey !== currentKey) {
					creatorStartKey = currentKey;
					ingestTimelineTelemetryEvents([{
						event_type: 'playback_start',
						post_id: props.postData.id,
						media_id: props.mediaItem.id,
						session_id: props.feedSessionId || state.sessionId,
						playback_session_id: state.sessionId,
						feed_type: 'reels',
						source: 'reels'
					}]);
				}
			};

			const collectWatchTime = (leaving = false) => {
				const { watchedMs, looped } = watchClock.sample(videoPlayerRef.value,
					(props.active || leaving) && state.isPlaying && !state.isBuffering && !state.lifecycleSuspended
					&& !props.blocked && !state.manualPaused && document.visibilityState !== 'hidden');
				state.watchMsSinceFlush += watchedMs;
				state.totalWatchMs += watchedMs;
				return looped;
			};

			const flushVideoTelemetry = (eventType = 'video_watch', options = {}) => {
				collectWatchTime();

				if(! props.postData?.id || ! props.mediaItem?.id || ! videoPlayerRef.value) {
					return false;
				}

				const watchSeconds = Math.round(state.watchMsSinceFlush / 100) / 10;
				const durationSeconds = videoDurationSeconds();
				const completionRate = durationSeconds ? Math.min(5, Math.round((state.totalWatchMs / 1000 / durationSeconds) * 10000) / 10000) : 0;
				const interactionSignal = options.emitInteraction
					? buildReelInteractionSignal({
						postId: props.postData.id,
						eventType: eventType,
						watchMs: state.watchMsSinceFlush,
						totalWatchMs: state.totalWatchMs,
						durationSeconds: durationSeconds,
						completionRate: completionRate,
						loopCount: state.loopCount
					})
					: null;

				if(interactionSignal) {
					context.emit('interaction', interactionSignal);
				}

				if(watchSeconds < (eventType === 'video_skip' ? 0.1 : 1) && eventType !== 'video_loop') {
					if(state.isPlaying) {
						startWatchSession();
					}

					return false;
				}
				if(props.sponsoredAdId && eventType === 'video_watch') {
					recordSponsoredEvent('video_watch', {
						watch_time_seconds: watchSeconds,
						completion_rate: completionRate
					});
				}

				ingestTimelineTelemetryEvents([{
						event_type: eventType,
						playback_clock_version: 2,
						post_id: props.postData.id,
						media_id: props.mediaItem.id,
						watch_time_seconds: watchSeconds,
						duration_seconds: durationSeconds,
						current_time_seconds: Math.round((videoPlayerRef.value.currentTime || 0) * 10) / 10,
						completion_rate: completionRate,
						loop_count: state.loopCount,
						session_id: props.feedSessionId || state.sessionId,
						playback_session_id: state.sessionId,
						feed_type: 'reels',
						source: 'reels',
						position: props.position,
						is_muted: state.isMuted,
						first_frame_ms: state.firstFrameMs,
						stall_count: state.stallCount,
						swipe_away_ms: Math.round(state.totalWatchMs),
						'3s_view': state.totalWatchMs >= 3000,
						'50p_complete': completionRate >= 0.5,
						'95p_complete': completionRate >= 0.95,
						mute_state: state.isMuted ? 'muted' : 'unmuted',
						visible_window_index: props.position
					}]);

				state.watchMsSinceFlush = 0;
				state.loopCount = 0;

				if(state.isPlaying) {
					startWatchSession();
				}
			};

			const startTelemetryTimer = () => {
				stopTelemetryTimer();

				state.telemetryTimer = setInterval(() => {
					flushVideoTelemetry('video_watch');
				}, 5000);
			};

			const destroyHlsInstance = () => {
				startupQualityPromoter.reset();
				configuredSource = null;
				hlsManifestReady = false;
				transferredHlsListeners.forEach(({ event, listener }) => {
					hlsInstance?.off?.(event, listener);
				});
				transferredHlsListeners = [];
				if(playbackController) {
					playbackController.destroy();
					playbackController = null;
					hlsInstance = null;
					return;
				}
				if(hlsInstance) {
					hlsInstance.destroy();
					hlsInstance = null;
				}
			};

			const resetPlaybackState = (resetSession = false, preserveVisualFrame = false) => {
				nativeRecovery.reset();
				terminalErrorReason = null;
				entryPlayback.cancel();
				retriedStartupLoad = false;
				state.showEntryPlay = false;
				const hadVisualFrame = state.hasVisualFrame;
				cancelVisualFrameReveal();
				cancelVisualFrameReveal = () => {};
				clearBufferRecoveryTimer();
				clearBufferingGraceTimer();
				clearStartupBufferTimeout();
				transferredMediaReady = false;
				state.isLoaded = false;
					state.isReadyForPlayback = false;
					state.isPlaying = false;
					state.isBuffering = false;
					state.hasStartedPlayback = false;
					state.startupQualityFallbackApplied = false;
					state.showBufferIndicator = false;
					state.showRetry = false;
					state.hasVisualFrame = preserveVisualFrame && hadVisualFrame;
					state.sourceSwitching = preserveVisualFrame && (hadVisualFrame || Boolean(posterUrl.value));
					state.playbackTime = 0;
				state.durationSeconds = 0;
				watchClock.pause();
				if(!preserveVisualFrame) {
					state.totalWatchMs = 0;
					state.watchMsSinceFlush = 0;
				}
				state.loopCount = 0;
				state.firstFrameMs = 0;
				state.playbackActivatedAt = Number(props.handoff?.startedAt || Date.now());
				state.lastPlaybackTime = 0;
				state.bufferedBar = 0;
				state.stallCount = 0;
				state.retryCount = 0;
				state.lastReportedRendition = '';

				if(resetSession) {
					state.sessionId = `reel-video-${Date.now()}-${Math.random().toString(36).slice(2)}`;
				}
			};

			const applyFallbackSource = () => {
				const fallbackSource = getDirectPlaybackFallback(props.mediaItem);
				const previousTransport = state.forceMp4Fallback ? 'mp4' : playbackSource.value.transport;

				if(! fallbackSource?.url || fallbackSource.url === state.nativeVideoUrl) {
					return false;
				}

				const resumePosition = homeEntry && ! state.hasStartedPlayback
					? Number(homeEntry.entryPosition || 0)
					: Number(videoPlayerRef.value?.currentTime || state.playbackTime || 0);
				state.sourceSwitching = Boolean(state.hasVisualFrame || posterUrl.value);
				destroyHlsInstance();
				state.nativeVideoUrl = fallbackSource.url;
				state.forceMp4Fallback = true;
				if(previousTransport === 'hls') {
					recordPlaybackMetric('media_fallback', 1, { rendition: 'mp4' });
				}
				resetPlaybackState(false, true);
				state.resumePosition = resumePosition;
				state.playbackActivatedAt = Number(homeEntry?.startedAt || props.handoff?.startedAt || Date.now());
				if(homePlaybackPending) beginStartupBufferWait();
				if(homeEntry) {
					homeEntrySource = {
						key: `${props.mediaItem?.id}:${fallbackSource.transport}:${fallbackSource.url}`,
						video: videoPlayerRef.value
					};
					return true;
				}

				nextTick(() => {
					const videoElement = videoPlayerRef.value;

					if(videoElement) {
						videoElement.load();

							if(videoElement.readyState >= 1) {
								handleLoadedMetadata();
							}

							if(videoElement.readyState >= 2) {
								handleLoadedData();
							}
						}
					});

				return true;
			};

				const recoverPlayback = () => {
				if(state.bufferRecoveryTimer) {
					return;
				}

				if(! props.active || props.blocked || state.manualPaused) {
					return;
				}

				state.bufferRecoveryTimer = setTimeout(() => {
					state.bufferRecoveryTimer = null;
					if(! props.active || props.blocked || state.manualPaused || ! state.isBuffering) {
						return;
					}

					if(!hlsInstance && nativeRecovery.shouldWait(videoPlayerRef.value, isSlowNetworkProfile(state.networkProfile))) {
						playVideo();
						if(state.isBuffering) recoverPlayback();
						return;
					}
					if(state.retryCount >= 3) {
						if(!hlsInstance || !applyFallbackSource()) markPlaybackTerminalError('retry_limit');
						return;
					}
					state.retryCount += 1;
					nativeRecovery.reset();

					if(hlsInstance) {
						if(isSlowNetworkProfile(state.networkProfile) && Number.isInteger(hlsInstance.currentLevel) && hlsInstance.currentLevel > 0) {
							const minimumLevel = Number.isInteger(hlsInstance.minAutoLevel) ? hlsInstance.minAutoLevel : 0;
							hlsInstance.nextLevel = Math.max(minimumLevel, hlsInstance.currentLevel - 1);
						}

						try {
							startHlsLoad();
						}
						catch(error) {
							if(! applyFallbackSource()) {
								markPlaybackTerminalError();
							}
						}
					}
					else if(videoPlayerRef.value) {
						state.resumePosition = Number(videoPlayerRef.value.currentTime || state.playbackTime || 0);
						try {
							videoPlayerRef.value.load();
						}
						catch(error) {}
					}

					playVideo();
				}, state.networkProfile.stallRecoveryDelayMs);
				};

				const warmNativePlayback = () => {
					const videoElement = videoPlayerRef.value;

					if(! videoElement || ! state.nativeVideoUrl || ! shouldWarmPlayback.value) {
						return;
					}

					videoElement.preload = videoPreload.value;

				if(!homeEntry && videoElement.networkState === 0 && !videoElement.currentSrc) {
						try {
							videoElement.load();
						}
						catch(error) {}
					}
				};

				let reactionPeopleOpen = false, resumeAfterReactionPeople = false;
                const reactionPeopleVisibility = (event) => {
                    if (event.detail?.open) {
                        resumeAfterReactionPeople = Boolean(props.active && videoPlayerRef.value && !videoPlayerRef.value.paused && !state.manualPaused);
                        reactionPeopleOpen = true;
                        pauseVideo();
                    } else {
                        reactionPeopleOpen = false;
                        if (resumeAfterReactionPeople && props.active && document.visibilityState !== 'hidden') playVideo();
                        resumeAfterReactionPeople = false;
                    }
                };
                const playVideo = () => {
					if(reactionPeopleOpen || props.blocked || !props.active || state.showRetry || state.showEntryPlay || state.manualPaused || state.lifecycleSuspended) {
						return false;
					}

					const requestSequence = ++playbackRequestSequence;
					const requestedVideo = videoPlayerRef.value;

					state.playRequested = true;
					if(requestedVideo && configuredSource?.video !== requestedVideo && !state.nativeVideoUrl) {
						configurePlaybackSource();
					}

					if(homePlaybackPending && ! state.hasStartedPlayback && state.isLoaded && requestedVideo) {
						setMuted();
						entryPlayback.play(requestedVideo, () => colibriEventBus.emit('media:pause-all'));
						return;
					}

					// Native HLS can stay at HAVE_METADATA until playback is requested.
					const nativeMetadataReady = !hlsInstance && Boolean(state.nativeVideoUrl) && requestedVideo?.readyState >= 1;
					if(! requestedVideo || ! state.isLoaded || (!state.isReadyForPlayback && !nativeMetadataReady)) {
						if(props.active && ! state.manualPaused) {
							state.isBuffering = true;
							showBufferingAfterGrace();
							beginStartupBufferWait();
							syncPlaybackWindow();
						}

						return false;
					}

					setMuted();
					colibriEventBus.emit('media:pause-all');

					requestedVideo.play().then(() => {
						if(requestSequence !== playbackRequestSequence || ! props.active || requestedVideo !== videoPlayerRef.value) {
							if(! props.active) requestedVideo.pause();
							return;
						}

						state.playRequested = true;
					if(! state.isPlaying) {
						state.isPlaying = true;
						state.hasStartedPlayback = true;
						clearStartupBufferTimeout();
						startWatchSession();
						startTelemetryTimer();
					}

					state.isBuffering = false;
						state.showRetry = false;
				}).catch((error) => {
						if(requestSequence !== playbackRequestSequence || ! props.active) return;
						if(error?.name === 'AbortError') {
							return;
						}

						// A saved unmuted preference cannot satisfy mobile autoplay policy.
						// Retry the same ready frame muted; the user can unmute with the
						// sound button, which clears this one-session fallback.
						if(error?.name === 'NotAllowedError' && ! state.autoplayMuted && videoPlayerRef.value) {
							state.autoplayMuted = true;
							state.isMuted = true;
							videoPlayerRef.value.muted = true;
							playVideo();
							return;
						}
					state.isPlaying = false;
					state.isBuffering = false;
						state.showBufferIndicator = false;
					stopTelemetryTimer();
						markPlaybackTerminalError();
				});
			};

			const pauseVideo = (options = {}) => {
				collectWatchTime(Boolean(options.emitInteraction));
				watchClock.pause();
				playbackRequestSequence++;
				entryPlayback.cancel();
				clearStartupBufferTimeout();
				persistResumePosition();
				if(videoPlayerRef.value) {
					videoPlayerRef.value.pause();
				}

				state.isPlaying = false;
				state.isBuffering = false;
				const skipped = options.emitInteraction && state.totalWatchMs > 0
					&& state.totalWatchMs < videoDurationSeconds() * 350;
				flushVideoTelemetry(skipped ? 'video_skip' : 'video_watch', options);
				stopTelemetryTimer();
				clearBufferRecoveryTimer();
			};

			const togglePlay = () => {
				if(props.blocked || ! props.active) {
					return false;
				}

				const currentlyPlaying = state.isPlaying || (! homePlaybackPending && (state.playRequested || (! state.manualPaused && props.active)));

				if(homePlaybackPending && ! currentlyPlaying && ! state.hasStartedPlayback) {
					playEntryManually();
					return;
				}

				if(currentlyPlaying) {
					state.manualPaused = true;
					state.playRequested = false;
					pauseVideo();
				}
				else {
					state.manualPaused = false;
					state.playRequested = true;
					state.showRetry = false;
					recordPlaybackMetric('media_play_request', 0, {
						rendition: playbackSource.value.transport
					});
					playVideo();
				}
			};

			const restorePlaybackSnapshot = (snapshot = {}) => {
				state.manualPaused = Boolean(snapshot.manualPaused);
				state.playRequested = Boolean(snapshot.playRequested);

				if(snapshot.shouldPlay) {
					state.showRetry = false;
					playVideo();
				}
				else if(state.manualPaused) {
					state.playRequested = false;
					pauseVideo();
				}
			};

			playbackGestureController = createReelPlaybackGestureController({
				getPlaybackSnapshot: () => ({
					manualPaused: state.manualPaused,
					playRequested: state.playRequested,
					shouldPlay: state.isPlaying || state.playRequested || (! state.manualPaused && props.active)
				}),
				onSingleTap: togglePlay,
				onDoubleTap: () => context.emit('double-tap'),
				restorePlayback: restorePlaybackSnapshot
			});

			const handleSurfaceTap = () => {
				playbackGestureController?.handleTap();
			};

			const retryPlayback = () => {
				state.showRetry = false;
				state.retryCount = 0;
				state.startupQualityFallbackApplied = false;
				retriedStartupLoad = false;
				state.manualPaused = false;
				state.playRequested = true;
				state.isBuffering = true;
				showBufferingAfterGrace();

				if(hlsInstance) {
					try {
						startHlsLoad();
					}
					catch(error) {
						if(! applyFallbackSource()) {
							markPlaybackTerminalError();
						}
					}
				}
				else if(videoPlayerRef.value) {
					state.resumePosition = Number(videoPlayerRef.value.currentTime || state.playbackTime || 0);
					videoPlayerRef.value.load();
				}

				playVideo();
			};

			const handleEntrySeeked = () => {
				watchClock.pause();
				if(props.active && state.isPlaying && !state.isBuffering) watchClock.resume(videoPlayerRef.value);
				if(homePlaybackPending && ! state.hasStartedPlayback) handlePlaybackBufferProgress();
			};

			const playEntryManually = () => {
				if(state.showEntryPlay) entryPlayback.cancel();
				state.showEntryPlay = false;
				state.manualPaused = false;
				playVideo();
			};

			const toggleMute = () => {
				state.isMuted = ! state.isMuted;
				state.autoplayMuted = false;
				if(homeEntry) homeEntry.muted = state.isMuted;

				if(videoPlayerRef.value) {
					videoPlayerRef.value.muted = state.isMuted;
				}

				localStorage.setItem('videoPlayerMuted', state.isMuted ? '1' : '0');
				if(!state.isMuted && props.active && videoPlayerRef.value?.paused && !state.manualPaused) {
					videoPlayerRef.value.play().catch(() => {
						state.showEntryPlay = true;
					});
				}
			};

				const handlePlaying = () => {
				if(homePlaybackPending && ! state.hasStartedPlayback) return;
					if(reactionPeopleOpen || ! props.active || ! videoPlayerRef.value || videoPlayerRef.value.paused) {
						videoPlayerRef.value?.pause?.();
						return;
					}

					if(state.stallStartedAt > 0) {
						recordPlaybackMetric('media_stall_duration', Math.min(600000, Math.max(0, performance.now() - state.stallStartedAt)), {
							rendition: hlsInstance ? 'hls' : 'mp4'
						});
						state.stallStartedAt = 0;
					}
					const recoveredFromStall = state.isBuffering && state.retryCount > 0;
					if(recoveredFromStall) {
						recordPlaybackMetric('media_recovery', state.retryCount, {
							rendition: hlsInstance ? 'hls' : 'mp4'
						});
					}

					state.isPlaying = true;
					state.hasStartedPlayback = true;
					state.isBuffering = false;
					state.showBufferIndicator = false;
					state.showRetry = false;
					state.retryCount = 0;
					state.playRequested = true;
					clearBufferRecoveryTimer();
					clearBufferingGraceTimer();
					const videoWidth = Number(videoPlayerRef.value?.videoWidth || 0);
					const videoHeight = Number(videoPlayerRef.value?.videoHeight || 0);
					const videoShortEdge = videoWidth > 0 && videoHeight > 0 ? Math.min(videoWidth, videoHeight) : videoHeight;
					const isHlsSource = ! state.forceMp4Fallback && playbackSource.value.transport === 'hls';
					const renditionShortEdge = isHlsSource && videoShortEdge > 0
						? [180, 240, 360, 480, 720, 1080].reduce((closest, candidate) => {
							return Math.abs(candidate - videoShortEdge) < Math.abs(closest - videoShortEdge) ? candidate : closest;
						}, 180)
						: 0;
					const rendition = isHlsSource ? (renditionShortEdge ? `${renditionShortEdge}p` : 'hls') : 'mp4';
					if(rendition !== state.lastReportedRendition) {
						state.lastReportedRendition = rendition;
						recordPlaybackMetric('media_rendition', renditionShortEdge || videoShortEdge || 1, { rendition: rendition });
					}
					markVisualFrameReady();
					updatePlaybackReadiness();
				startWatchSession();
				startTelemetryTimer();
					if(props.sponsoredAdId && ! sponsoredVideoStarted) {
						sponsoredVideoStarted = true;
						recordSponsoredEvent('video_start');
					}
			};

			const handleWaiting = () => {
				if(homePlaybackPending && ! state.hasStartedPlayback) {
					playVideo();
					return;
				}
				if(! props.active || props.blocked || state.manualPaused) {
					return;
				}

				if(! state.isBuffering) {
					state.stallCount += 1;
					state.stallStartedAt = performance.now();
					recordPlaybackMetric('media_stall', 1, {
						rendition: hlsInstance ? 'hls' : 'mp4'
					});
				}
				collectWatchTime();
				watchClock.pause();
				state.isBuffering = true;
				showBufferingAfterGrace();
				updatePlaybackReadiness();
				recoverPlayback();
			};

			const handleNativeError = () => {
				if(homePlaybackPending && ! state.hasStartedPlayback) {
					if(! applyFallbackSource()) markPlaybackTerminalError();
					return;
				}
				if(hlsInstance) {
					return;
				}

				if(! applyFallbackSource()) {
					handleWaiting();
				}
			};

			const handleHlsError = (event, data) => {
				if(data?.type === Hls.ErrorTypes.NETWORK_ERROR) {
					state.isBuffering = true;
					showBufferingAfterGrace();
					recoverPlayback();
				}

				if(! data?.fatal) {
					return;
				}

				switch(data.type) {
					case Hls.ErrorTypes.NETWORK_ERROR:
						if(! applyFallbackSource()) {
							try {
								startHlsLoad();
							}
							catch(error) {
								markPlaybackTerminalError();
							}
						}
						break;
					case Hls.ErrorTypes.MEDIA_ERROR:
						state.retryCount += 1;
						if(state.retryCount > 3) {
							if(! applyFallbackSource()) {
								markPlaybackTerminalError('hls_media_retry_limit');
							}
							break;
						}
						try {
							hlsInstance?.recoverMediaError();
						}
						catch(error) {
							if(! applyFallbackSource()) {
								markPlaybackTerminalError();
							}
						}
						break;
					default:
						if(! applyFallbackSource()) {
							markPlaybackTerminalError();
						}
						break;
				}
			};

			const configurePlaybackSource = () => {
				const videoElement = videoPlayerRef.value;
				if(! shouldAttachPlaybackSource.value || !shouldWarmPlayback.value || !videoElement) return;

				const hasTransferredHandoff = Boolean(props.handoff?.handoffToken);
				const preferDirectHandoff = hasTransferredHandoff && !homeEntry;
				if(preferDirectHandoff && directPlaybackSource.value?.url) state.forceMp4Fallback = true;

				const source = state.forceMp4Fallback
					? (directPlaybackSource.value || playbackSource.value)
					: playbackSource.value;

				if(! source.url) return;

				const sourceKey = `${props.mediaItem?.id}:${source.transport}:${source.url}`;
				if(configuredSource?.key === sourceKey && configuredSource.video === videoElement) return;
				if(homeEntry && homeEntrySource?.key === sourceKey && homeEntrySource.video === videoElement) return;

				const firstHomeSource = homeEntry && ! homeEntrySource;
				const position = homeEntrySource && homeEntry
					? videoElement.currentTime
					: Math.max(resumePositionForCurrentMedia(), props.active && !homeEntry ? restoreLifecyclePosition() : 0);
				state.sourceSwitching = Boolean(state.hasVisualFrame || posterUrl.value);
				destroyHlsInstance();
				resetPlaybackState(false, true);
				configuredSource = { key: sourceKey, video: videoElement };
				state.resumePosition = position;
				state.playbackActivatedAt = Number(homeEntry?.startedAt || props.handoff?.startedAt || Date.now());
				if(homeEntry) homeEntrySource = { key: sourceKey, video: videoElement };
				if(firstHomeSource) recordEntryMetric('reel_handoff_attempt');

				const transferredHandoff = props.handoff?.handoffToken
					? takeReelPlaybackHandoff(props.handoff.handoffToken, props.mediaItem.id)
					: null;
				if(transferredHandoff) {
					const controller = transferredHandoff.controller;
					const instance = transferredHandoff.hlsInstance;
					// A Home entry mounts a different video element. Reusing the old
					// MediaSource URL can fail before the browser decodes a frame.
					if(transferredHandoff.oldVideoElement !== videoElement && (homeEntry || /Android.*\bwv\b/i.test(navigator.userAgent))) {
						controller?.discardHandoff?.(transferredHandoff);
					}
					else if(source.transport === 'hls' && source.url === transferredHandoff.source?.url && controller && instance) {
						controller.setCallbacks({
							onFatalError: () => {
								if(! homeEntry || state.hasStartedPlayback || ! applyFallbackSource()) markPlaybackTerminalError();
							},
							onFallback: () => {
								const fallback = getDirectPlaybackFallback(props.mediaItem);
								state.forceMp4Fallback = Boolean(fallback?.url);
								state.nativeVideoUrl = fallback?.url || '';
								state.resumePosition = Number(videoElement.currentTime || transferredHandoff.currentTime || 0);
								hlsInstance = null;
								hlsManifestReady = false;
								recordPlaybackMetric('media_fallback', 1, { rendition: 'mp4' });
							},
							onRendition: (shortEdge) => {
								recordPlaybackMetric('media_rendition', shortEdge, { rendition: `${shortEdge}p` });
							}
						});
						hlsInstance = instance;
						playbackController = controller;
						hlsManifestReady = true;
						applyReelPreloadPolicy(instance, preloadPolicy.value);

						const onTransferredFragmentBuffered = () => {
							handlePlaybackBufferProgress();
							if(preloadPolicy.value.prewarmingNext && bufferedAheadSeconds() >= preloadPolicy.value.nextBufferSeconds) {
								instance.stopLoad();
							}
						};
						instance.on(Hls.Events.FRAG_BUFFERED, onTransferredFragmentBuffered);
						transferredHlsListeners.push({ event: Hls.Events.FRAG_BUFFERED, listener: onTransferredFragmentBuffered });

						if(controller.attachTransferredMedia(transferredHandoff, videoElement)) {
							transferredMediaReady = true;
							state.playRequested = Boolean(props.active);
							state.isReadyForPlayback = true;
							nextTick(() => {
								if(videoPlayerRef.value?.readyState >= 1) {
									handleLoadedMetadata();
								}
								if(videoPlayerRef.value?.readyState >= 2) {
									handleLoadedData();
								}
								if(props.active && ! props.blocked) {
									playVideo();
								}
							});

							return;
						}
						transferredHlsListeners.forEach(({ event, listener }) => instance.off?.(event, listener));
						transferredHlsListeners = [];
						playbackController = null;
						hlsInstance = null;
						hlsManifestReady = false;
						controller.discardHandoff?.(transferredHandoff);
					}
					else {
						controller?.discardHandoff?.(transferredHandoff);
					}
				}

				const useHlsJs = shouldUseHlsJs(source, Hls);

				if(useHlsJs) {
					const instance = new Hls({
						autoStartLoad: false,
						enableWorker: true,
						capLevelToPlayerSize: false,
						lowLatencyMode: false,
						testBandwidth: false,
						backBufferLength: state.networkProfile.reelsBackBufferLength,
						startLevel: preloadPolicy.value.startLevel,
						abrEwmaDefaultEstimate: preloadPolicy.value.abrEwmaDefaultEstimate,
						maxBufferLength: preloadPolicy.value.maxBufferLength,
						maxMaxBufferLength: preloadPolicy.value.maxMaxBufferLength
					});
					hlsInstance = instance;
					hlsManifestReady = false;
					applyReelPreloadPolicy(instance, preloadPolicy.value);

					instance.on(Hls.Events.ERROR, handleHlsError);
					instance.on(Hls.Events.MANIFEST_PARSED, () => {
						if(hlsInstance !== instance) {
							return;
						}

						hlsManifestReady = true;
						const startupQuality = applyReelStartupQualityPolicy(instance, preloadPolicy.value.preferredShortEdge, instance.abrEwmaDefaultEstimate);
						if(props.active) startupQualityPromoter.start(startupQuality.preferredLevel);
						if(state.startupQualityFallbackApplied) {
							chooseSustainableStartupLevel();
						}
						else if(props.active) {
							beginStartupBufferWait();
						}

						syncPlaybackWindow();
						handleLoadedMetadata();
					});
					instance.on(Hls.Events.FRAG_BUFFERED, (event, data) => {
						const stats = data?.frag?.stats;
						if (stats?.loaded > 0 && stats.loading?.end - stats.loading?.start >= 50) {
							recordReelBandwidth(instance.bandwidthEstimate);
						}
						if(props.active) startupQualityPromoter.update(instance, videoPlayerRef.value);
						handlePlaybackBufferProgress();
						if(preloadPolicy.value.prewarmingNext && bufferedAheadSeconds() >= preloadPolicy.value.nextBufferSeconds) {
							hlsInstance?.stopLoad();
						}
					});
					instance.on(Hls.Events.LEVEL_SWITCHED, (event, data) => {
						syncBuffered();
						const level = hlsInstance?.levels?.[data?.level];
						const width = Number(level?.width || 0);
						const height = Number(level?.height || 0);
						const shortEdge = width > 0 && height > 0 ? Math.min(width, height) : height;
						if(shortEdge > 0) {
							recordPlaybackMetric('media_rendition', shortEdge, {
								rendition: `${shortEdge}p`
							});
						}
					});
					instance.on(Hls.Events.MEDIA_ATTACHED, () => {
						if(hlsInstance !== instance) {
							return;
						}

						instance.loadSource(source.url);
					});
					instance.attachMedia(videoElement);

					return;
				}

				state.nativeVideoUrl = source.url;
				if(homeEntry) return;

				nextTick(() => {
					const nextVideoElement = videoPlayerRef.value;

					if(! nextVideoElement) {
						return;
					}

					nextVideoElement.load();

						if(nextVideoElement.readyState >= 1) {
							handleLoadedMetadata();
						}

						if(nextVideoElement.readyState >= 2) {
							handleLoadedData();
						}
					});
				};

			const syncPlaybackWindow = () => {
				// stopLoad cancels pending playlist requests. Let loadSource finish
				// the manifest before starting or stopping the segment loader.
				if(hlsInstance && hlsManifestReady) {
					try {
						applyReelPreloadPolicy(hlsInstance, preloadPolicy.value);
						if(!state.lifecycleSuspended && preloadPolicy.value.allowMediaLoad && (!preloadPolicy.value.prewarmingNext || bufferedAheadSeconds() < preloadPolicy.value.nextBufferSeconds)) {
							// An activation can happen while the neighbor is still buffering.
							if(!hlsInstance.loadingEnabled) startHlsLoad();
						}
						else if(hlsInstance.loadingEnabled) {
							hlsInstance.stopLoad();
						}
					}
					catch(error) {}
					}

					warmNativePlayback();
				};

			const suspendPlaybackForLifecycle = () => {
				persistResumePosition();
				persistLifecyclePosition();
				state.lifecycleSuspended = true;
				pauseVideo();
				if(hlsManifestReady) hlsInstance?.stopLoad();
			};

			const resumePlaybackAfterLifecycle = () => {
				if(! state.lifecycleSuspended) {
					return;
				}

				state.lifecycleSuspended = false;
				if(! props.active || props.blocked || state.manualPaused) {
					return;
				}

				state.showRetry = false;
				state.playRequested = true;
				applyRememberedResumePosition();
				syncPlaybackWindow();

				nextTick(() => {
					if(! videoPlayerRef.value) {
						return;
					}

					if(! playbackController && ! state.nativeVideoUrl && ! videoPlayerRef.value.currentSrc) {
						configurePlaybackSource();
					}

					playVideo();
				});
			};

			const handleVisibilityChange = () => {
				if(document.visibilityState === 'hidden') {
					suspendPlaybackForLifecycle();
				}
				else {
					resumePlaybackAfterLifecycle();
				}
			};

			const handlePageHide = () => suspendPlaybackForLifecycle();
			const handlePageShow = () => resumePlaybackAfterLifecycle();
			const handleAppResume = () => resumePlaybackAfterLifecycle();

			const releasePlaybackSource = () => {
				persistResumePosition();
				pauseVideo();
				destroyHlsInstance();
				state.nativeVideoUrl = '';
				homeEntrySource = null;
				resetPlaybackState(false);
			};

				watch(shouldAttachPlaybackSource, (shouldAttach) => {
					if(shouldAttach) {
						nextTick(() => {
							configurePlaybackSource();
							syncPlaybackWindow();

							if(props.active) {
								playVideo();
							}
						});
					}
					else {
						releasePlaybackSource();
					}
				});

				watch(
					() => [sourceUrl.value, playbackSource.value.transport, directPlaybackSource.value?.url || ''],
					(nextSource, previousSource) => {
						if(! previousSource || nextSource.every((value, index) => value === previousSource[index])) {
							return;
						}

						if(shouldAttachPlaybackSource.value) {
							nextTick(() => {
								configurePlaybackSource();
								syncPlaybackWindow();

								if(props.active) {
									playVideo();
								}
							});
						}
						else {
							releasePlaybackSource();
						}
					},
					{ flush: 'post' }
				);

				watch(() => props.active, (isActive) => {
				if(isActive) {
					nativeRecovery.reset();
					const shouldRestorePosition = wasPreviouslyActive && !state.hasVisualFrame;
					wasPreviouslyActive = true;
					state.manualPaused = false;
					state.showRetry = false;
					state.playRequested = true;
					if(hlsInstance && hlsManifestReady && Number(hlsInstance.autoLevelCapping) >= 0) {
						startupQualityPromoter.start(Number(hlsInstance.autoLevelCapping));
					}
					if(shouldRestorePosition) {
						applyRememberedResumePosition({ resetBelowThreshold: true });
					}
					syncPlaybackWindow();

					nextTick(() => {
						playVideo();
					});
				}
				else {
					if(wasPreviouslyActive) {
						persistResumePosition();
					}
					homePlaybackPending = false;
					homeEntry = null;
					homeEntrySource = null;
					state.showEntryPlay = false;
					pauseVideo({
						emitInteraction: true
					});
					syncPlaybackWindow();
				}
			});

			watch(() => [props.distanceFromActive, props.isNext, props.activeReady], () => {
				if(shouldWarmPlayback.value && !configuredSource) configurePlaybackSource();
				syncPlaybackWindow();
			}, { flush: 'post' });

			watch(videoPlayerRef, video => {
				if(!video || !shouldWarmPlayback.value) return;
				configurePlaybackSource();
				syncPlaybackWindow();
				if(props.active) playVideo();
			}, { flush: 'post' });

			watch(() => props.blocked, (isBlocked) => {
				if(isBlocked) {
					pauseVideo({
						emitInteraction: props.active
					});
				}
				else if(props.active) {
					playVideo();
				}
			});

			watch(() => props.mediaItem?.id, () => {
				homePlaybackPending = false;
				homeEntry = null;
				homeEntrySource = null;
				state.showEntryPlay = false;
				pauseVideo({
					emitInteraction: props.active
				});
					state.forceMp4Fallback = false;
				state.presentationSignature = '';
				state.sessionId = `reel-video-${Date.now()}-${Math.random().toString(36).slice(2)}`;
				configurePlaybackSource();
					if(props.active) {
						beginStartupBufferWait();
					}
			});

			watch(() => state.networkProfile.profile, () => {
				if(shouldAttachPlaybackSource.value) {
					configurePlaybackSource();
					syncPlaybackWindow();
					if(props.active) {
						beginStartupBufferWait();
					}
				}
				else {
					releasePlaybackSource();
				}
			});

			onMounted(() => {
                window.addEventListener('zulors:reaction-people-visibility', reactionPeopleVisibility);
				wasPreviouslyActive = Boolean(props.active);
				setMuted();
				document.addEventListener('visibilitychange', handleVisibilityChange);
				window.addEventListener('pagehide', handlePageHide);
				window.addEventListener('pageshow', handlePageShow);
				window.addEventListener('focus', handlePageShow);
				window.addEventListener('zulors:app-resume', handleAppResume);
				unsubscribeNetworkProfile = subscribeNetworkProfile((networkProfile) => {
					state.networkProfile = networkProfile;
				});

				if(shouldAttachPlaybackSource.value) {
					configurePlaybackSource();
					syncPlaybackWindow();
					if(props.active) {
						playVideo();
					}
				}
			});

			onBeforeUnmount(() => {
                window.removeEventListener('zulors:reaction-people-visibility', reactionPeopleVisibility);
				cancelVisualFrameReveal();
				playbackGestureController?.reset();
				persistResumePosition();
				persistLifecyclePosition();
				document.removeEventListener('visibilitychange', handleVisibilityChange);
				window.removeEventListener('pagehide', handlePageHide);
				window.removeEventListener('pageshow', handlePageShow);
				window.removeEventListener('focus', handlePageShow);
				window.removeEventListener('zulors:app-resume', handleAppResume);

				unsubscribeNetworkProfile?.();
				pauseVideo({
					emitInteraction: props.active
				});
				destroyHlsInstance();
				clearBufferRecoveryTimer();
				clearBufferingGraceTimer();
				clearStartupBufferTimeout();
			});

			return {
				videoPlayerRef: videoPlayerRef,
				state: state,
				sourceUrl: sourceUrl,
				posterUrl: posterUrl,
				handlePosterLoaded: handlePosterLoaded,
					nativeVideoUrl: nativeVideoUrl,
					videoPreload: videoPreload,
					captionTracks,
					captionsEnabled,
					showBufferIndicator: showBufferIndicator,
					showPosterCover: showPosterCover,
					canRenderVideo: canRenderVideo,
					displayProgress: displayProgress,
					handleSurfaceTap: handleSurfaceTap,
					retryPlayback: retryPlayback,
					handleLoadedMetadata: handleLoadedMetadata,
					handleLoadedData: handleLoadedData,
					handleCanPlay: handleCanPlay,
				handlePlaying: handlePlaying,
					handleEntrySeeked: handleEntrySeeked,
					playEntryManually: playEntryManually,
				handleWaiting: handleWaiting,
				handleNativeError: handleNativeError,
				syncProgress: syncProgress,
				syncBuffered: syncBuffered,
				handlePlaybackBufferProgress: handlePlaybackBufferProgress,
				toggleMute: toggleMute
			};
		},
		components: {
			PrimaryIconButton: PrimaryIconButton,
			SvgIcon: SvgIcon
		}
	});
</script>
