<template>
    <audio ref="remoteAudioRef" class="call-remote-audio" aria-hidden="true" autoplay playsinline></audio>

    <div
        v-if="callStore.isVisible"
        class="call-overlay-root fixed inset-0 isolate z-[1200]"
        v-bind:class="isMini ? 'pointer-events-none' : 'pointer-events-auto'">
        <button
            v-if="isMini"
            type="button"
            class="pointer-events-auto fixed bottom-5 left-1/2 flex h-12 max-w-[calc(100vw-2rem)] -translate-x-1/2 items-center gap-3 rounded-lg border border-bord-pr bg-bg-pr px-4 text-left shadow-2xl"
            v-on:click.stop.prevent="onExpand">
            <span class="flex size-8 shrink-0 items-center justify-center rounded-full bg-green-600 text-white">
                <SvgIcon name="phone" type="line" classes="size-4"></SvgIcon>
            </span>
            <span class="min-w-0">
                <span class="block truncate text-par-s font-semibold text-lab-pr">{{ callStore.title }}</span>
                <span class="block text-par-xs text-lab-sc">{{ durationText }}</span>
            </span>
        </button>

        <div v-else class="call-overlay-backdrop pointer-events-auto absolute inset-0 flex min-h-full items-center justify-center overflow-y-auto bg-[#111315] px-4 py-8 text-white">
            <div class="call-overlay-card pointer-events-auto relative z-10 flex min-h-full w-full flex-col justify-between bg-gradient-to-b from-[#25282b] via-[#17191b] to-[#101112] p-5 sm:p-8">
                <div class="flex items-center justify-between">
                    <span class="flex size-11 items-center justify-center rounded-xl border border-white/10 bg-white/5 text-white/80" aria-hidden="true">
                        <SvgIcon name="phone" type="line" classes="size-5"></SvgIcon>
                    </span>
                    <span class="text-par-s font-medium text-white/60">{{ callStore.isIncoming ? 'Incoming audio call' : 'Audio call' }}</span>
                    <button
                        v-if="callStore.isActive && !isMini"
                        v-bind:aria-label="'Minimize call'"
                        type="button"
                        class="flex size-11 items-center justify-center rounded-xl border border-white/10 bg-white/5 text-white/80 transition-colors hover:bg-white/10 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white motion-reduce:transition-none"
                        v-on:click.stop.prevent="onMinimize">
                        <SvgIcon name="chevron-down" type="line" classes="size-5"></SvgIcon>
                    </button>
                    <span v-else class="size-11" aria-hidden="true"></span>
                </div>

                <div class="call-overlay-body py-8 text-center">
                    <div class="call-overlay-avatar relative mx-auto flex size-32 items-center justify-center overflow-hidden rounded-full border border-white/15 bg-white/10 text-white shadow-xl sm:size-40">
                        <img v-if="callStore.avatarUrl" v-bind:src="callStore.avatarUrl" class="size-full object-cover" alt="">
                        <span v-else class="text-title-1 font-bold">{{ avatarInitial }}</span>
                        <span v-if="callStore.status === 'ringing'" class="call-avatar-pulse absolute inset-0 rounded-full border border-white/30" aria-hidden="true"></span>
                    </div>

                    <h3 class="call-overlay-title mt-6 truncate text-title-2 font-semibold text-white sm:text-title-1">{{ callStore.title }}</h3>
                    <p class="mt-2 text-par-m text-white/65" aria-live="polite">{{ statusText }}</p>

                    <div v-if="callStore.isActive" class="mt-4 flex flex-wrap justify-center gap-2">
                        <span class="rounded-lg border border-white/10 bg-white/5 px-3 py-1.5 text-par-xs font-medium text-white/75">
                            {{ routeBadgeText }}
                        </span>
                        <span
                            v-if="networkBadgeText"
                            class="rounded-lg px-3 py-1.5 text-par-xs font-medium"
                            v-bind:class="networkBadgeClass">
                            {{ networkBadgeText }}
                        </span>
                    </div>

                    <p v-if="callStore.error" class="mx-auto mt-4 max-w-sm rounded-xl border border-red-300/20 bg-red-400/10 px-4 py-3 text-par-s font-medium text-red-100" role="alert">
                        {{ callStore.error }}
                    </p>
                    <button
                        v-if="callStore.isActive && callStore.audioPlaybackBlocked"
                        type="button"
                        class="mt-4 rounded-xl bg-white px-4 py-3 text-par-s font-semibold text-neutral-900 shadow-sm transition-transform active:scale-[.98] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white motion-reduce:transition-none"
                        v-on:click.stop.prevent="onResumeAudio">
                        Tap to enable call audio
                    </button>
                    <p v-if="callStore.isActive && callStore.remoteMuted" class="mt-3 text-par-s font-medium text-white/60">
                        The other person is muted
                    </p>

                    <div v-if="callStore.isIncoming" class="call-overlay-controls mx-auto mt-10 grid w-full max-w-sm grid-cols-3 gap-3 sm:gap-6">
                        <button
                            type="button"
                            class="flex flex-col items-center gap-3 text-par-s font-medium text-white/85 focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-white"
                            v-on:click.stop.prevent="onDecline">
                            <span class="call-overlay-control-icon flex size-[72px] items-center justify-center rounded-full bg-rose-600 text-white shadow-lg transition-transform active:scale-95 motion-reduce:transition-none">
                                <SvgIcon name="x" type="solid" classes="size-6"></SvgIcon>
                            </span>
                            <span>Decline</span>
                        </button>
                        <button
                            type="button"
                            class="flex flex-col items-center gap-3 text-par-s font-medium text-white/85 focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-white"
                            v-on:click.stop.prevent="onOpenChat">
                            <span class="call-overlay-control-icon flex size-[64px] items-center justify-center rounded-full border border-white/10 bg-white/10 text-white transition-colors hover:bg-white/15 motion-reduce:transition-none">
                                <SvgIcon name="message-circle-02" type="line" classes="size-6"></SvgIcon>
                            </span>
                            <span>Chat</span>
                        </button>
                        <button
                            type="button"
                            class="flex flex-col items-center gap-3 text-par-s font-medium text-white/85 disabled:cursor-wait disabled:opacity-60 focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-white"
                            v-bind:disabled="callStore.isAnswering"
                            v-on:click.stop.prevent="onAnswer">
                            <span class="call-overlay-control-icon flex size-[72px] items-center justify-center rounded-full bg-emerald-500 text-white shadow-lg transition-transform active:scale-95 motion-reduce:transition-none">
                                <SvgIcon name="phone" type="line" classes="size-6"></SvgIcon>
                            </span>
                            <span>Answer</span>
                        </button>
                    </div>

                    <div v-else class="call-overlay-controls mx-auto mt-10 grid w-full max-w-sm grid-cols-3 gap-x-3 gap-y-7">
                        <button
                            type="button"
                            class="flex flex-col items-center gap-2 text-par-xs font-medium text-white/85 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white"
                            v-on:click.stop.prevent="onSpeakerToggle">
                            <span class="call-overlay-control-icon flex size-[68px] items-center justify-center rounded-full border border-white/10 bg-white/10 text-white transition-colors hover:bg-white/15 motion-reduce:transition-none">
                                <SvgIcon v-bind:name="callStore.speakerEnabled ? 'volume-max' : 'volume-x'" type="line" classes="size-6"></SvgIcon>
                            </span>
                            <span>Speaker</span>
                        </button>

                        <button
                            type="button"
                            class="flex flex-col items-center gap-2 text-par-xs font-medium text-white/85 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white"
                            v-on:click.stop.prevent="onOpenChat">
                            <span class="call-overlay-control-icon flex size-[68px] items-center justify-center rounded-full border border-white/10 bg-white/10 text-white transition-colors hover:bg-white/15 motion-reduce:transition-none">
                                <SvgIcon name="message-circle-02" type="line" classes="size-6"></SvgIcon>
                            </span>
                            <span>Chat</span>
                        </button>

                        <button
                            type="button"
                            class="flex flex-col items-center gap-2 text-par-xs font-medium text-white/85 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white"
                            v-on:click.stop.prevent="onMuteToggle">
                            <span class="call-overlay-control-icon flex size-[68px] items-center justify-center rounded-full border border-white/10 bg-white/10 text-white transition-colors hover:bg-white/15 motion-reduce:transition-none">
                                <SvgIcon v-bind:name="callStore.isMuted ? 'volume-x' : 'microphone-01'" type="line" classes="size-6"></SvgIcon>
                            </span>
                            <span>{{ callStore.isMuted ? 'Unmute' : 'Mute' }}</span>
                        </button>

                        <div v-if="!callStore.usesNativeCallEngine" class="col-span-3 mx-auto flex w-full max-w-xs flex-col gap-2 px-3 text-left text-par-xs text-white/70">
                            <label for="call-output-volume" class="flex items-center justify-between"><span>Call volume</span><span>{{ volumePercent }}%</span></label>
                            <input id="call-output-volume" type="range" min="0" max="100" step="1" v-bind:value="volumePercent" class="w-full accent-white" v-on:input="onVolumeChange">
                        </div>
                        <p v-else class="col-span-3 text-center text-par-xs text-white/60">Use your device volume buttons to adjust call volume.</p>

                        <button
                            type="button"
                            class="col-start-2 flex flex-col items-center gap-2 text-par-xs font-medium text-white/85 disabled:cursor-wait disabled:opacity-60 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white"
                            v-bind:disabled="isEnding"
                            v-on:click.stop.prevent="onEndCall">
                            <span class="call-overlay-control-icon flex size-[72px] items-center justify-center rounded-full bg-rose-600 text-white shadow-lg transition-transform active:scale-95 motion-reduce:transition-none">
                                <SvgIcon name="phone" type="line" classes="size-6 rotate-[135deg]"></SvgIcon>
                            </span>
                            <span>End</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>

<script>
    import { computed, defineComponent, onBeforeUnmount, ref, watch } from 'vue';
    import { useRouter } from 'vue-router';

    export default defineComponent({
        props: {
            callStore: {
                type: Object,
                required: true
            }
        },
        setup: function(props) {
            const router = useRouter();
            const remoteAudioRef = ref(null);
            const lastControlActionAt = ref(0);
            const formatDuration = (seconds) => {
                const safeSeconds = Math.max(0, Number(seconds || 0));
                const minutes = Math.floor(safeSeconds / 60);
                const remainingSeconds = safeSeconds % 60;

                return `${String(minutes).padStart(2, '0')}:${String(remainingSeconds).padStart(2, '0')}`;
            };

            const detachRemoteStream = () => {
                if(! remoteAudioRef.value) {
                    return;
                }

                try {
                    remoteAudioRef.value.pause?.();
                    remoteAudioRef.value.srcObject = null;
                    remoteAudioRef.value.removeAttribute?.('src');
                    remoteAudioRef.value.load?.();
                }
                catch(error) {}
            };
            const runControlAction = (callback) => {
                const now = Date.now();

                if(now - lastControlActionAt.value < 320) {
                    return false;
                }

                lastControlActionAt.value = now;

                // Invoke immediately so browser user activation is available for audio playback.
                try {
                    Promise.resolve(callback?.()).catch(() => {});
                }
                catch(error) {}

                return true;
            };
            const routeLabel = (route) => {
                if(route === 'speaker') {
                    return 'Speaker';
                }

                if(route === 'bluetooth') {
                    return 'Bluetooth';
                }

                if(route === 'wired') {
                    return 'Headset';
                }

                if(route === 'browser') {
                    return 'Browser audio';
                }

                return 'Earpiece';
            };

            const attachRemoteStream = () => {
                if(! remoteAudioRef.value) {
                    return;
                }

                props.callStore.attachRemoteOutputElement?.(remoteAudioRef.value);

                if(! props.callStore.remoteStream) {
                    detachRemoteStream();

                    return;
                }

                if(remoteAudioRef.value.srcObject !== props.callStore.remoteStream) {
                    remoteAudioRef.value.srcObject = props.callStore.remoteStream;
                }

                remoteAudioRef.value.volume = remoteVolume();
                remoteAudioRef.value.muted = remoteVolume() <= 0;
                Promise.resolve(remoteAudioRef.value.play?.())
                    .then(() => props.callStore.clearAudioPlaybackBlocked?.())
                    .catch(() => props.callStore.markAudioPlaybackBlocked?.());
            };
            const retryRemoteAudioPlayback = () => {
                Promise.resolve(remoteAudioRef.value?.play?.())
                    .then(() => props.callStore.clearAudioPlaybackBlocked?.())
                    .catch(() => props.callStore.markAudioPlaybackBlocked?.());
            };
            const onResumeAudio = () => {
                if(props.callStore.peer?.resumeAudioPlayback) {
                    Promise.resolve(props.callStore.resumeAudioPlayback())
                        .then((resumed) => {
                            if(! resumed) {
                                retryRemoteAudioPlayback();
                            }
                        })
                        .catch(() => retryRemoteAudioPlayback());

                    return;
                }

                retryRemoteAudioPlayback();
            };
            const remoteVolume = () => {
                const normalizedVolume = Number(props.callStore.remoteOutputVolumeLevel);

                return Math.max(0, Math.min(1, Number.isFinite(normalizedVolume) ? normalizedVolume : 1));
            };

            watch(() => props.callStore.remoteStream, attachRemoteStream, {
                immediate: true
            });
            watch(() => props.callStore.status, (status) => {
                if(['idle', 'ended', 'missed', 'declined', 'busy', 'failed'].includes(status)) {
                    detachRemoteStream();
                }
            });
            watch(() => props.callStore.speakerEnabled, () => {
                if(remoteAudioRef.value) {
                    remoteAudioRef.value.volume = remoteVolume();
                    remoteAudioRef.value.muted = remoteVolume() <= 0;
                }
            });
            watch(() => props.callStore.audioRouteSettling, () => {
                if(remoteAudioRef.value) {
                    remoteAudioRef.value.volume = remoteVolume();
                    remoteAudioRef.value.muted = remoteVolume() <= 0;
                }
            });
            watch(() => props.callStore.remoteOutputVolumeLevel, () => {
                if(remoteAudioRef.value) {
                    remoteAudioRef.value.volume = remoteVolume();
                    remoteAudioRef.value.muted = remoteVolume() <= 0;
                }
            });
            watch(() => props.callStore.peer, () => {
                if(remoteAudioRef.value) {
                    props.callStore.attachRemoteOutputElement?.(remoteAudioRef.value);
                }
            });
            onBeforeUnmount(() => {
                props.callStore.attachRemoteOutputElement?.(null);
                detachRemoteStream();
            });

            const durationText = computed(() => {
                return formatDuration(props.callStore.durationSeconds);
            });
            const ringCountdownText = computed(() => {
                if(props.callStore.status !== 'ringing' || ! props.callStore.ringSecondsRemaining) {
                    return '';
                }

                return formatDuration(props.callStore.ringSecondsRemaining);
            });
            const remoteAudioPending = computed(() => {
                return props.callStore.status === 'connected'
                    && props.callStore.mediaProvider === 'agora'
                    && Number(props.callStore.durationSeconds || 0) >= 5
                    && props.callStore.remoteAudioLive !== true
                    && ! props.callStore.remoteMuted
                    && ! props.callStore.audioPlaybackBlocked;
            });

            return {
                remoteAudioRef: remoteAudioRef,
                onExpand: () => runControlAction(() => props.callStore.expand()),
                onMinimize: () => runControlAction(() => props.callStore.minimize()),
                onDecline: () => runControlAction(() => props.callStore.declineCall()),
                onAnswer: () => runControlAction(() => props.callStore.answerCall()),
                onResumeAudio: () => runControlAction(onResumeAudio),
                onSpeakerToggle: () => runControlAction(() => props.callStore.toggleSpeaker()),
                onMuteToggle: () => runControlAction(() => props.callStore.toggleMute()),
                onEndCall: () => runControlAction(() => props.callStore.endCall()),
                onOpenChat: () => {
                    const chatId = props.callStore.call?.chat_id;

                    if(chatId) {
                        runControlAction(() => {
                            props.callStore.minimize();

                            return router.push({ name: 'messenger_chat', params: { chat_id: chatId } });
                        });
                    }
                    else {
                        runControlAction(() => props.callStore.minimize());
                    }
                },
                isEnding: computed(() => Boolean(props.callStore.finalizingCallUuid)),
                onVolumeChange: (event) => props.callStore.setRemoteOutputVolume?.(Number(event.target.value) / 100),
                volumePercent: computed(() => Math.round(Math.max(0, Math.min(1, Number(props.callStore.remoteOutputVolumeLevel || 0))) * 100)),
                isMini: computed(() => {
                    return props.callStore.minimized && props.callStore.status === 'connected';
                }),
                avatarInitial: computed(() => {
                    return String(props.callStore.title || 'Z').charAt(0).toUpperCase();
                }),
                durationText: durationText,
                remoteAudioPending: remoteAudioPending,
                routeBadgeText: computed(() => {
                    if(props.callStore.usesNativeCallEngine) {
                        return routeLabel(props.callStore.nativeAudioRoute);
                    }

                    return props.callStore.speakerEnabled ? 'Speaker' : 'Browser audio';
                }),
                networkBadgeText: computed(() => {
                    if(remoteAudioPending.value) {
                        return 'One-way audio';
                    }

                    if(props.callStore.networkState === 'stable') {
                        return '';
                    }

                    if(props.callStore.networkState === 'reconnecting') {
                        return 'Reconnecting';
                    }

                    if(props.callStore.networkState === 'poor') {
                        return 'Poor network';
                    }

                    if(props.callStore.networkState === 'weak') {
                        return 'Weak network';
                    }

                    return '';
                }),
                networkBadgeClass: computed(() => {
                    return remoteAudioPending.value || ['poor', 'reconnecting'].includes(props.callStore.networkState)
                        ? 'border border-rose-300/20 bg-rose-400/10 text-rose-100'
                        : 'border border-amber-300/20 bg-amber-400/10 text-amber-100';
                }),
                statusText: computed(() => {
                    if(props.callStore.status === 'ringing' && props.callStore.direction === 'incoming') {
                        return ringCountdownText.value ? `Incoming voice call · ${ringCountdownText.value}` : 'Incoming voice call';
                    }

                    if(props.callStore.status === 'ringing') {
                        return ringCountdownText.value ? `Calling... ${ringCountdownText.value}` : 'Calling...';
                    }

                    if(['accepted', 'connecting'].includes(props.callStore.status)) {
                        if(props.callStore.networkState === 'reconnecting') {
                            return 'Reconnecting...';
                        }

                        return 'Connecting...';
                    }

                    if(props.callStore.status === 'connected') {
                        if(remoteAudioPending.value) {
                            return 'Waiting for the other person\'s audio';
                        }

                        if(
                            props.callStore.mediaProvider === 'agora'
                            && ! props.callStore.remoteStream
                            && ! props.callStore.nativeRemoteAudioConnected
                        ) {
                            return 'Connecting audio...';
                        }

                        if(props.callStore.qualityNotice) {
                            return props.callStore.durationSeconds
                                ? `${props.callStore.qualityNotice} · ${durationText.value}`
                                : props.callStore.qualityNotice;
                        }

                        return props.callStore.durationSeconds ? `Connected · ${durationText.value}` : 'Connected';
                    }

                    if(props.callStore.status === 'declined') {
                        return 'Call declined';
                    }

                    if(props.callStore.status === 'busy') {
                        return 'Busy';
                    }

                    if(props.callStore.status === 'missed') {
                        return 'Missed call';
                    }

                    return 'Call ended';
                })
            };
        }
    });
</script>

<style scoped>
    .call-remote-audio {
        display: none;
        pointer-events: none;
    }

    .call-overlay-root,
    .call-overlay-backdrop {
        touch-action: manipulation;
    }

    .call-overlay-root {
        pointer-events: auto;
        -webkit-tap-highlight-color: transparent;
    }

    .call-overlay-backdrop {
        padding: 0;
    }

    .call-overlay-card {
        min-height: 100svh;
        max-height: 100svh;
        overflow-y: auto;
        overscroll-behavior: contain;
        padding-top: max(1.25rem, env(safe-area-inset-top));
        padding-bottom: max(1.25rem, env(safe-area-inset-bottom));
    }

    .call-overlay-card,
    .call-overlay-card button {
        pointer-events: auto;
        touch-action: manipulation;
    }

    .call-avatar-pulse {
        animation: call-avatar-pulse 1.8s ease-out infinite;
    }

    @keyframes call-avatar-pulse {
        0% { transform: scale(1); opacity: 0.7; }
        100% { transform: scale(1.24); opacity: 0; }
    }

    @media (prefers-reduced-motion: reduce) {
        .call-avatar-pulse { animation: none; }
    }

    .call-overlay-card button {
        user-select: none;
        -webkit-user-select: none;
        -webkit-touch-callout: none;
    }

    @supports not (height: 100svh) {
        .call-overlay-card {
            max-height: calc(100vh - 2rem);
        }
    }

    @media (orientation: landscape) and (max-height: 520px) {
        .call-overlay-backdrop {
            align-items: center;
            padding: 0;
        }

        .call-overlay-card {
            max-width: none;
            max-height: 100svh;
            min-height: 100svh;
        }

        .call-overlay-body {
            padding-bottom: 1rem;
        }

        .call-overlay-avatar {
            width: 4.25rem;
            height: 4.25rem;
        }

        .call-overlay-title {
            margin-top: 0.75rem;
        }

        .call-overlay-controls {
            margin-top: 1rem;
            gap: 0.75rem;
        }

        .call-overlay-control-icon {
            width: 3rem;
            height: 3rem;
        }
    }
</style>
