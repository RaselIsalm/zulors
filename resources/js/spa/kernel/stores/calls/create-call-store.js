import { defineStore } from 'pinia';
import { markRaw } from 'vue';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
import BRD from '@/kernel/websockets/brd/index.js';
import { createAgoraAudioCallPeer, isAgoraAudioCallSupported, warmAgoraAudioCallEngine } from '@/kernel/services/calls/agora-audio-call.js';
import { createNativeAgoraAudioCallPeer, isNativeAgoraAudioCallSupported, warmNativeAgoraAudioCallEngine } from '@/kernel/services/calls/native-agora-audio-call.js';
import { createAudioCallPeer, isAudioCallSupported } from '@/kernel/services/calls/webrtc-audio-call.js';
import { shouldForceReconnectHangup, shouldWatchDegradedCallRecovery } from './network-recovery.js';
import { queueMetric } from '@/kernel/services/performance/index.js';

const finalStatuses = ['ended', 'missed', 'declined', 'busy', 'failed'];
const connectingStatuses = ['ringing', 'accepted', 'connecting'];
const parseDurationMs = (value, fallback) => {
    const number = Number(value);

    if(! Number.isFinite(number)) {
        return fallback;
    }

    return Math.max(30000, Math.min(120000, number));
};
const defaultRingTimeoutSeconds = 40;
const connectionTimeoutSeconds = 60;
const callReconnectGraceMs = parseDurationMs(import.meta.env.VITE_CALL_RECONNECT_GRACE_MS, 60000);
const degradedConnectionTimeoutSeconds = Math.ceil(callReconnectGraceMs / 1000);
const reconnectTimeoutSeconds = Math.ceil(callReconnectGraceMs / 1000);
const heartbeatIntervalMs = 10000;
const qualityReportThrottleMs = 10000;
const iceServerRefreshSkewMs = 60000;
const callStartCooldownMs = 3500;
const rateLimitedCallStartCooldownMs = 15000;
const busyCallMessage = 'User is busy on another call.';
const incomingRingIntervalMs = 3200;
const outgoingRingIntervalMs = 4200;
const speakerRouteSettleMs = 260;
const nativeAudioPermissionEventName = 'zulors:audio-permission';
const nativeAudioPermissionTimeoutMs = 15000;
const nativeAudioPermissionPollIntervalMs = 300;
const connectingSyncIntervalMs = 4000;
const initialConnectingSyncDelayMs = 1200;
const uiFrameYieldDelayMs = 16;
const outgoingIceSignalDrainDelayMs = 32;
const peerSetupDrainDelayMs = 48;
const reconnectPeerSetupDrainDelayMs = 120;
const isLikelyMobileBrowserCallClient = () => {
    if(typeof navigator === 'undefined') {
        return false;
    }

    const userAgent = String(navigator.userAgent || navigator.vendor || '');
    const touchPoints = Number(navigator.maxTouchPoints || 0);

    return /Android|webOS|iPhone|iPad|iPod|BlackBerry|IEMobile|Opera Mini|Mobile/i.test(userAgent)
        || touchPoints > 1;
};
const parseUnitVolume = (value, fallback) => {
    const number = Number(value);

    if(! Number.isFinite(number)) {
        return fallback;
    }

    return Math.max(0, Math.min(1, number));
};
const browserCallQuietVolume = parseUnitVolume(import.meta.env.VITE_CALL_BROWSER_QUIET_VOLUME, 0.8);
const browserCallMobileQuietVolume = parseUnitVolume(import.meta.env.VITE_CALL_BROWSER_MOBILE_QUIET_VOLUME, 0.8);
const browserCallMaximumVolume = parseUnitVolume(import.meta.env.VITE_CALL_BROWSER_MAX_VOLUME, 1);
const browserCallSpeakerVolume = Math.min(
    browserCallMaximumVolume,
    parseUnitVolume(import.meta.env.VITE_CALL_BROWSER_SPEAKER_VOLUME, 1)
);
const getDefaultBrowserQuietVolume = () => {
    return isLikelyMobileBrowserCallClient()
        ? browserCallMobileQuietVolume
        : browserCallQuietVolume;
};

const finalStatusForReason = (reason) => {
    if(reason === 'no_answer') {
        return 'missed';
    }

    if(['connection_lost', 'connection_timeout', 'ice_failed'].includes(reason)) {
        return 'failed';
    }

    return 'ended';
};

const getErrorStatus = (error) => {
    return Number(error?.response?.status || 0);
};

const isRetryableCallEndError = (error) => {
    const status = getErrorStatus(error);

    return status === 0 || status === 408 || status === 429 || status >= 500;
};

const retryCallControl = async (callback) => {
    for(let attempt = 1; attempt <= 3; attempt += 1) {
        await new Promise((resolve) => {
            window.setTimeout(resolve, attempt * 350);
        });

        try {
            await callback();

            return true;
        }
        catch(error) {
            if(! isRetryableCallEndError(error)) {
                return false;
            }
        }
    }

    return false;
};

const getErrorData = (error) => {
    return error?.response?.data || {};
};

const makeSilentCallError = (message = '') => {
    const error = new Error(message || 'Call request ignored.');

    error.__zulorsSilentCallToast = true;

    return error;
};

const browserDeviceLabel = () => {
    if(typeof navigator === 'undefined') {
        return 'browser';
    }

    return String(navigator.userAgent || 'browser').slice(0, 180);
};

const isBusyCallError = (error) => {
    const data = getErrorData(error);

    return getErrorStatus(error) === 409
        || data?.reason === 'busy'
        || data?.status === 'busy'
        || data?.data?.reason === 'busy'
        || data?.data?.status === 'busy';
};

const normalizeCallPayload = (payload = {}) => {
    if(payload?.data?.call) {
        return payload.data.call;
    }

    if(payload?.call) {
        return payload.call;
    }

    return payload;
};

const normalizeEventData = (event = {}) => {
    return event?.data || event || {};
};

const createCallStore = ({ storeId, useAuthStore }) => defineStore(storeId, {
    state: () => {
        return {
            call: null,
            direction: null,
            status: 'idle',
            error: '',
            minimized: false,
            isMuted: false,
            remoteMuted: false,
            audioPlaybackBlocked: false,
            speakerEnabled: false,
            localStream: null,
            remoteStream: null,
            peer: null,
            peerSetupPromise: null,
            mediaProvider: 'webrtc',
            callEngine: 'web',
            mediaSession: null,
            activeChannel: null,
            offerSent: false,
            mediaReadySent: false,
            connectedSignalSent: false,
            isAnswering: false,
            durationSeconds: 0,
            durationTimer: null,
            ringSecondsRemaining: 0,
            ringTimeoutTimer: null,
            connectionTimeoutTimer: null,
            remoteAudioWatchdogTimer: null,
            degradedConnectionTimeoutTimer: null,
            reconnectTimeoutTimer: null,
            heartbeatTimer: null,
            heartbeatFlushTimer: null,
            ringToneContext: null,
            ringToneTimer: null,
            ringToneTimeouts: [],
            ringToneNodes: [],
            nativeRingtoneActive: false,
            audioRouteSettling: false,
            audioRouteSettleTimer: null,
            remoteOutputVolumeLevel: getDefaultBrowserQuietVolume(),
            networkState: 'stable',
            qualityNotice: '',
            reconnectCount: 0,
            lastQualityReportAt: 0,
            lastQualitySignature: '',
            iceServers: null,
            iceServersExpiresAt: 0,
            isStarting: false,
            isStartCoolingDown: false,
            startCooldownTimer: null,
            finalizingCallUuid: null,
            resetTimer: null,
            mediaSetupAttempt: 0,
            heartbeatInFlight: false,
            pendingHeartbeatFlush: false,
            pendingCallMediaEvents: [],
            nextCallMediaEventId: 1,
            mediaReadyAtMs: 0,
            firstRemoteAudioAtMs: 0,
            answerStartedAtMs: 0,
            reconnectStartedAtMs: 0,
            appVisibility: 'visible',
            lastEngineActivityAtMs: 0,
            heartbeatVisibilityHandler: null,
            heartbeatFocusHandler: null,
            heartbeatPageHideHandler: null,
            heartbeatPageShowHandler: null,
            microphonePermissionPromise: null,
            remoteAudioLive: false,
            remoteAudioLastActiveAtMs: 0,
            remoteAudioHealthReason: '',
            nativeRemoteAudioConnected: false,
            nativeAudioRoute: 'earpiece',
            busyNoticeCallUuids: [],
            connectingSyncTimer: null,
            syncingCurrentCall: false,
            pendingPeerSetupTasks: [],
            peerSetupDrainScheduled: false,
            peerSetupDraining: false,
            pendingIceSignals: [],
            iceSignalDrainScheduled: false,
            pendingOutgoingIceSignals: [],
            outgoingIceSignalDrainScheduled: false,
            outgoingIceSignalInFlight: false
        };
    },
    getters: {
        isVisible: function() {
            return Boolean(this.call && this.status !== 'idle');
        },
        isIncoming: function() {
            return this.direction === 'incoming' && this.status === 'ringing';
        },
        isOutgoing: function() {
            return this.direction === 'outgoing' && this.status === 'ringing';
        },
        shouldSyncPendingCallState: function() {
            if(! this.call?.call_uuid) {
                return false;
            }

            if(['accepted', 'connecting'].includes(this.status)) {
                return true;
            }

            return this.direction === 'outgoing' && this.status === 'ringing';
        },
        isActive: function() {
            return ['accepted', 'connecting', 'connected'].includes(this.status);
        },
        isFinal: function() {
            return finalStatuses.includes(this.status);
        },
        currentUserId: function() {
            return useAuthStore().userData?.id;
        },
        otherUser: function() {
            const authUserId = this.currentUserId;

            if(! this.call) {
                return {};
            }

            if(this.call.initiator_id === authUserId) {
                return this.call.relations?.receiver || {};
            }

            return this.call.relations?.initiator || {};
        },
        title: function() {
            return this.otherUser?.name || 'Zulors call';
        },
        avatarUrl: function() {
            return this.otherUser?.avatar_url || null;
        },
        canUseAudio: function() {
            return isAudioCallSupported() || isAgoraAudioCallSupported() || isNativeAgoraAudioCallSupported();
        },
        hasNativeAudioBridge: function() {
            return typeof window !== 'undefined' && Boolean(window.ZulorsCallAudio);
        },
        usesNativeCallEngine: function() {
            return this.callEngine === 'android-native';
        },
        isFinalizing: function() {
            return Boolean(this.finalizingCallUuid);
        }
    },
    actions: {
        canStartCall: function(chatData = {}) {
            return Boolean(
                this.canUseAudio
                && chatData?.chat_id
                && ! chatData?.is_group
                && chatData?.type !== 'group'
                && ! chatData?.chat_info?.meta?.relationship?.block?.blocking
                && ! this.isStarting
                && ! this.isStartCoolingDown
                && ! this.isVisible
            );
        },
        startCall: async function(chatData = {}, mediaType = 'audio') {
            if(this.isStarting || this.isStartCoolingDown) {
                throw makeSilentCallError();
            }

            if(! this.canStartCall(chatData)) {
                throw new Error('Audio call is not available for this chat.');
            }

            if(mediaType !== 'audio') {
                throw new Error('Video calls are not available yet.');
            }

            this.unlockAudioFeedback();
            this.isStarting = true;
            this.startCallCooldown(callStartCooldownMs);

            let response = null;

            try {
                response = await colibriAPI().messenger().with({
                    chat_id: chatData.chat_id,
                    media_type: mediaType
                }).sendTo('calls/start');
            }
            catch(error) {
                if(isBusyCallError(error)) {
                    this.error = busyCallMessage;
                    throw new Error(busyCallMessage);
                }

                if(getErrorStatus(error) === 429) {
                    this.startCallCooldown(rateLimitedCallStartCooldownMs);
                    throw makeSilentCallError();
                }

                throw new Error(error.response?.data?.message || error.message || 'Unable to start audio call.');
            }
            finally {
                this.isStarting = false;
            }

            this.setCall(response.data.data.call, {
                direction: 'outgoing',
                status: 'ringing'
            });
            this.attachRealtimeChannel(this.call.chat_id);
            this.warmPreferredCallEngine();
        },
        bootstrapFromRouteOrCurrentCall: async function(options = {}) {
            const callUuid = options.callUuid || null;
            const chatId = options.chatId || null;
            const shouldClearBootIntent = Boolean(callUuid || chatId)
                && (Boolean(callUuid) || Boolean(options.intent) || options.action === 'answer');
            let call = false;

            if(callUuid) {
                try {
                    call = await this.fetchCall(callUuid, {
                        ...options,
                        skipFinal: true
                    });
                }
                catch(error) {
                    if(! [404, 410].includes(getErrorStatus(error))) {
                        throw error;
                    }
                }

                if(call) {
                    return call;
                }
            }

            if(chatId) {
                try {
                    call = await this.fetchCurrentCall(chatId, {
                        ...options,
                        skipFinal: true
                    });
                }
                catch(error) {
                    if(getErrorStatus(error) !== 404) {
                        throw error;
                    }
                }

                if(call) {
                    return call;
                }
            }

            if(
                shouldClearBootIntent
                && (
                    ! this.call?.call_uuid
                    || ! callUuid
                    || this.call.call_uuid === callUuid
                    || this.call.chat_id === chatId
                )
            ) {
                this.reset();
            }

            return false;
        },
        fetchCall: async function(callUuid, options = {}) {
            if(! callUuid) {
                return false;
            }

            const response = await colibriAPI().messenger().getFrom(`calls/${callUuid}`);
            const call = response.data.data.call;

            return await this.hydrateFetchedCall(call, options);
        },
        fetchCurrentCall: async function(chatId, options = {}) {
            if(! chatId) {
                return false;
            }

            const response = await colibriAPI().messenger()
                .params({
                    chat_id: chatId
                })
                .getFrom('calls/current');
            const call = response.data?.data?.call;

            if(! call?.call_uuid) {
                return false;
            }

            return await this.hydrateFetchedCall(call, options);
        },
        hydrateFetchedCall: async function(call, options = {}) {
            const normalizedCall = normalizeCallPayload(call);

            if(! normalizedCall?.call_uuid) {
                return false;
            }

            const direction = options.direction || (normalizedCall.receiver_id === this.currentUserId ? 'incoming' : 'outgoing');

            if(this.isVisible && this.call?.call_uuid !== normalizedCall.call_uuid && ! this.isFinal) {
                if(direction === 'incoming' && normalizedCall.receiver_id === this.currentUserId) {
                    this.sendBusyNotice(normalizedCall);
                }

                return false;
            }

            if(options.skipFinal && finalStatuses.includes(normalizedCall.status)) {
                if(this.isCurrentCall(normalizedCall)) {
                    this.finishCall(normalizedCall.status, 0);
                }

                return false;
            }

            this.setCall(normalizedCall, {
                direction: direction,
                status: normalizedCall.status || 'ringing'
            });
            this.minimized = false;
            this.attachRealtimeChannel(normalizedCall.chat_id);
            this.warmPreferredCallEngine();

            if(finalStatuses.includes(normalizedCall.status)) {
                this.finishCall(normalizedCall.status, 0);

                return normalizedCall;
            }

            if(options.action === 'answer' && direction === 'incoming' && normalizedCall.status === 'ringing') {
                await this.answerCall();

                return normalizedCall;
            }

            if(
                options.action === 'answer'
                && direction === 'incoming'
                && ['accepted', 'connecting', 'connected'].includes(normalizedCall.status)
            ) {
                await this.yieldToUiFrame();
                this.runPeerSetupInBackground({
                    callUuid: normalizedCall.call_uuid,
                    taskKey: 'background-answer-bootstrap',
                    delayMs: peerSetupDrainDelayMs,
                    onErrorMessage: 'Unable to start audio call.',
                    afterSetup: async () => {
                        if(this.mediaProvider === 'agora') {
                            this.markConnecting();

                            return true;
                        }

                        await this.sendSignal('ready', {});

                        return true;
                    }
                });
            }

            return normalizedCall;
        },
        answerCall: async function() {
            if(! this.call?.call_uuid) {
                return false;
            }

            if(this.isAnswering) {
                return false;
            }

            const callUuid = this.call.call_uuid;
            let answerAccepted = false;
            this.answerStartedAtMs = Date.now();

            this.isAnswering = true;
            this.status = 'connecting';
            this.stopRingingFeedback();
            this.startConnectionTimeoutTimer();
            this.startConnectingSyncTimer();
            await this.yieldToUiFrame();

            try {
                const response = await colibriAPI().messenger()
                    .sendTo(`calls/${callUuid}/answer`);
                answerAccepted = true;

                this.setCall(response.data.data.call, {
                    direction: 'incoming',
                    status: response.data.data.call.status || 'accepted'
                });
                this.minimized = false;
                this.attachRealtimeChannel(this.call.chat_id);
                this.warmPreferredCallEngine();
                await this.yieldToUiFrame();
                this.runPeerSetupInBackground({
                    callUuid: callUuid,
                    taskKey: 'answer-ready',
                    delayMs: peerSetupDrainDelayMs,
                    onErrorMessage: 'Unable to start audio call.',
                    afterSetup: async () => {
                        if(this.mediaProvider === 'agora') {
                            this.markConnecting();

                            return true;
                        }

                        await this.sendSignal('ready', {});

                        return true;
                    }
                });

                return true;
            }
            catch(error) {
                if(error.__zulorsSilentCallToast) {
                    return false;
                }

                this.error = error.message || 'Unable to start audio call.';
                this.finishCall('failed', 2600);

                try {
                    if(answerAccepted) {
                        await colibriAPI().messenger().with({
                            reason: 'connection_lost'
                        }).sendTo(`calls/${callUuid}/end`);
                    }
                    else {
                        await colibriAPI().messenger().sendTo(`calls/${callUuid}/decline`);
                    }
                }
                catch(declineError) {}

                return false;
            }
            finally {
                this.isAnswering = false;
            }
        },
        declineCall: async function() {
            if(! this.call?.call_uuid) {
                return false;
            }

            if(this.finalizingCallUuid === this.call.call_uuid) {
                this.finishCall('declined', 0);

                return true;
            }

            const callUuid = this.call.call_uuid;
            this.finalizingCallUuid = callUuid;
            this.finishCall('declined');

            try {
                await colibriAPI().messenger()
                    .sendTo(`calls/${callUuid}/decline`);
            }
            catch(error) {
                if(isRetryableCallEndError(error)) {
                    retryCallControl(() => colibriAPI().messenger()
                        .sendTo(`calls/${callUuid}/decline`)).catch(() => {});
                }
            }

            return true;
        },
        endCall: async function(reason = 'user_ended') {
            if(! this.call?.call_uuid) {
                this.finishCall('ended', 0);

                return false;
            }

            reason = typeof reason === 'string' && reason ? reason : 'user_ended';

            const callUuid = this.call.call_uuid;
            const finalStatus = finalStatusForReason(reason);

            if(this.finalizingCallUuid === callUuid) {
                this.finishCall(finalStatus, 0);

                return true;
            }

            this.finalizingCallUuid = callUuid;

            this.finishCall(finalStatus, reason === 'user_ended' ? 120 : 900);

            try {
                await colibriAPI().messenger().with({
                    reason: reason
                })
                    .sendTo(`calls/${callUuid}/end`);
            }
            catch(error) {
                if(isRetryableCallEndError(error)) {
                    retryCallControl(() => colibriAPI().messenger().with({
                        reason: reason
                    }).sendTo(`calls/${callUuid}/end`)).catch(() => {});
                }
            }

            return true;
        },
        sendSignal: async function(signalType, signal = {}, options = {}) {
            if(! this.call?.call_uuid || this.isFinal || this.finalizingCallUuid === this.call.call_uuid) {
                return false;
            }

            const syncCallState = options.syncCallState !== false;

            const response = await colibriAPI().messenger().with({
                signal_type: signalType,
                signal: signal || {}
            }).sendTo(`calls/${this.call.call_uuid}/signal`);

            if(! syncCallState) {
                return response;
            }

            const call = response.data?.data?.call;

            if(call?.call_uuid === this.call?.call_uuid) {
                this.setCall(call, {
                    status: call.status || this.status
                });

                if(call.status === 'connected') {
                    this.markConnected(false);
                }
            }

            return response;
        },
        queueOutgoingIceSignal: function(signal = {}) {
            if(! this.call?.call_uuid || this.isFinal || this.finalizingCallUuid === this.call.call_uuid) {
                return false;
            }

            this.pendingOutgoingIceSignals.push(signal || {});
            this.scheduleOutgoingIceSignalDrain();

            return true;
        },
        scheduleOutgoingIceSignalDrain: function(delayMs = outgoingIceSignalDrainDelayMs) {
            if(typeof window === 'undefined' || this.outgoingIceSignalDrainScheduled || this.outgoingIceSignalInFlight) {
                return false;
            }

            this.outgoingIceSignalDrainScheduled = true;

            window.setTimeout(() => {
                this.outgoingIceSignalDrainScheduled = false;
                this.drainOutgoingIceSignals().catch(() => {});
            }, Math.max(0, Number(delayMs || 0)));

            return true;
        },
        drainOutgoingIceSignals: async function() {
            if(this.outgoingIceSignalInFlight) {
                return false;
            }

            this.outgoingIceSignalInFlight = true;

            try {
                while(
                    this.pendingOutgoingIceSignals.length
                    && this.call?.call_uuid
                    && ! this.isFinal
                    && this.finalizingCallUuid !== this.call.call_uuid
                ) {
                    const signal = this.pendingOutgoingIceSignals.shift();

                    try {
                        await this.sendSignal('ice', signal, {
                            syncCallState: false
                        });
                    }
                    catch(error) {
                        if([404, 410].includes(getErrorStatus(error))) {
                            this.finishCall('failed', 0);

                            return false;
                        }
                    }

                    if(this.pendingOutgoingIceSignals.length) {
                        await this.yieldToUiFrame();
                    }
                }
            }
            finally {
                this.outgoingIceSignalInFlight = false;

                if(
                    this.pendingOutgoingIceSignals.length
                    && this.call?.call_uuid
                    && ! this.isFinal
                    && this.finalizingCallUuid !== this.call.call_uuid
                ) {
                    this.scheduleOutgoingIceSignalDrain();
                }
            }

            return true;
        },
        handleNotification: function(payload = {}) {
            const data = payload?.data || payload || {};
            const type = data.type || payload.type;
            const call = normalizeCallPayload(data);

            if(! call?.call_uuid) {
                return false;
            }

            if(type === 'call.missed') {
                if(this.call?.call_uuid === call.call_uuid) {
                    this.finishCall('missed');
                }

                return true;
            }

            if(call.receiver_id !== this.currentUserId) {
                return false;
            }

            this.handleIncoming({ data: { call: call } });

            return true;
        },
        handleIncoming: function(event = {}) {
            const call = normalizeCallPayload(normalizeEventData(event));

            if(! call?.call_uuid || call.receiver_id !== this.currentUserId) {
                return false;
            }

            if(this.isVisible && this.call?.call_uuid !== call.call_uuid) {
                this.sendBusyNotice(call);

                return false;
            }

            this.setCall(call, {
                direction: 'incoming',
                status: call.status || 'ringing'
            });
            this.attachRealtimeChannel(call.chat_id);
            this.warmPreferredCallEngine();
        },
        handleAnswered: async function(event = {}) {
            const call = normalizeCallPayload(normalizeEventData(event));

            if(! this.isCurrentCall(call)) {
                return false;
            }

            this.setCall(call, {
                status: call.status || 'accepted'
            });

            if(call.initiator_id === this.currentUserId) {
                try {
                    this.warmPreferredCallEngine();
                    await this.yieldToUiFrame();
                    this.runPeerSetupInBackground({
                        callUuid: call.call_uuid,
                        taskKey: 'caller-offer',
                        delayMs: peerSetupDrainDelayMs,
                        onErrorMessage: 'Unable to connect audio call.',
                        afterSetup: async () => {
                            if(this.mediaProvider === 'agora') {
                                this.markConnecting();

                                return true;
                            }

                            await this.createOffer();

                            return true;
                        }
                    });
                }
                catch(error) {
                    if(error.__zulorsSilentCallToast) {
                        return false;
                    }

                    this.error = error.message || 'Unable to connect audio call.';
                    await this.endCall();
                }
            }
        },
        warmPreferredCallEngine: function() {
            if(! this.canUseAudio || ! this.call?.call_uuid) {
                return false;
            }

            if(isNativeAgoraAudioCallSupported()) {
                warmNativeAgoraAudioCallEngine().catch(() => {});

                return true;
            }

            if(isAgoraAudioCallSupported()) {
                warmAgoraAudioCallEngine().catch(() => {});

                return true;
            }

            return false;
        },
        runPeerSetupInBackground: function({ callUuid = null, taskKey = null, afterSetup = null, afterFinally = null, onErrorMessage = 'Unable to connect audio call.', delayMs = peerSetupDrainDelayMs } = {}) {
            if(! callUuid || typeof window === 'undefined') {
                return false;
            }

            const alreadyQueued = this.pendingPeerSetupTasks.some((task) => {
                if(taskKey) {
                    return task?.callUuid === callUuid && task?.taskKey === taskKey;
                }

                return task?.callUuid === callUuid
                    && task?.afterSetup === afterSetup
                    && task?.afterFinally === afterFinally;
            });

            if(alreadyQueued) {
                return true;
            }

            this.pendingPeerSetupTasks.push({
                callUuid: callUuid,
                taskKey: taskKey,
                afterSetup: typeof afterSetup === 'function' ? afterSetup : null,
                afterFinally: typeof afterFinally === 'function' ? afterFinally : null,
                onErrorMessage: onErrorMessage
            });
            this.schedulePeerSetupDrain(delayMs);

            return true;
        },
        schedulePeerSetupDrain: function(delayMs = 0) {
            if(typeof window === 'undefined' || this.peerSetupDrainScheduled || this.peerSetupDraining) {
                return false;
            }

            this.peerSetupDrainScheduled = true;

            window.setTimeout(() => {
                this.peerSetupDrainScheduled = false;
                this.drainPeerSetupTasks().catch(() => {});
            }, Math.max(0, Number(delayMs || 0)));

            return true;
        },
        drainPeerSetupTasks: async function() {
            if(this.peerSetupDraining) {
                return false;
            }

            this.peerSetupDraining = true;

            try {
                while(this.pendingPeerSetupTasks.length) {
                    const task = this.pendingPeerSetupTasks.shift();
                    const runTaskFinally = async () => {
                        try {
                            await task?.afterFinally?.();
                        }
                        catch(error) {}
                    };

                    if(! task?.callUuid) {
                        await runTaskFinally();

                        continue;
                    }

                    if(! this.call?.call_uuid || this.call.call_uuid !== task.callUuid || this.isFinal || this.finalizingCallUuid === task.callUuid) {
                        await runTaskFinally();

                        continue;
                    }

                    try {
                        await this.yieldToUiFrame();
                        await this.setupPeer();

                        if(! this.call?.call_uuid || this.call.call_uuid !== task.callUuid || this.isFinal || this.finalizingCallUuid === task.callUuid) {
                            continue;
                        }

                        await this.yieldToUiFrame();
                        await task.afterSetup?.();
                    }
                    catch(error) {
                        if(error?.__zulorsSilentCallToast) {
                            continue;
                        }

                        if(this.call?.call_uuid === task.callUuid && ! this.isFinal) {
                            this.error = error.message || task.onErrorMessage || 'Unable to connect audio call.';
                            await this.sendQualityReport({
                                network_quality: 'poor',
                                issue: 'media_setup_failed',
                                connection_state: 'failed',
                                ice_connection_state: 'failed',
                                error_message: this.error
                            }).catch(() => {});
                            await this.endCall('connection_lost');
                        }
                    }
                    finally {
                        await runTaskFinally();
                    }
                }
            }
            finally {
                this.peerSetupDraining = false;

                if(this.pendingPeerSetupTasks.length) {
                    this.schedulePeerSetupDrain();
                }
            }

            return true;
        },
        queueIceSignalDrain: function(signal = {}) {
            if(! this.call?.call_uuid || this.isFinal || this.finalizingCallUuid === this.call.call_uuid) {
                return false;
            }

            this.pendingIceSignals.push(signal || {});

            if(this.iceSignalDrainScheduled) {
                return true;
            }

            this.iceSignalDrainScheduled = true;

            this.runPeerSetupInBackground({
                callUuid: this.call.call_uuid,
                taskKey: 'ice-drain',
                delayMs: peerSetupDrainDelayMs,
                onErrorMessage: 'Unable to connect audio call.',
                afterSetup: async () => {
                    while(
                        this.pendingIceSignals.length
                        && this.call?.call_uuid
                        && ! this.isFinal
                        && this.finalizingCallUuid !== this.call.call_uuid
                    ) {
                        const signals = this.pendingIceSignals.splice(0, 8);

                        await this.peer?.handleIceBatch?.(signals);

                        if(this.pendingIceSignals.length) {
                            await this.yieldToUiFrame();
                        }
                    }
                },
                afterFinally: async () => {
                    this.iceSignalDrainScheduled = false;

                    if(
                        this.pendingIceSignals.length
                        && this.call?.call_uuid
                        && ! this.isFinal
                        && this.finalizingCallUuid !== this.call.call_uuid
                    ) {
                        await this.yieldToUiFrame();
                        this.queueIceSignalDrain();
                    }
                }
            });

            return true;
        },
        handleDeclined: function(event = {}) {
            const call = normalizeCallPayload(normalizeEventData(event));

            if(this.isCurrentCall(call)) {
                this.finishCall('declined', 0);
            }
        },
        handleEnded: function(event = {}) {
            const call = normalizeCallPayload(normalizeEventData(event));

            if(this.isCurrentCall(call)) {
                this.finishCall(finalStatuses.includes(call.status) ? call.status : 'ended', 0);
            }
        },
        handleBusy: function(event = {}) {
            const data = normalizeEventData(event);

            if(data.reason === 'busy' || data.call?.status === 'busy') {
                this.error = busyCallMessage;
                this.finishCall('busy', 0);
            }
        },
        handleSignal: async function(event = {}) {
            const data = normalizeEventData(event);
            const call = normalizeCallPayload(data);

            if(! this.isCurrentCall(call) || data.sender_user_id === this.currentUserId) {
                return false;
            }

            try {
                if(this.mediaProvider === 'agora' && data.signal_type === 'ready') {
                    this.setCall(call, {
                        status: call.status || this.status
                    });

                    if(call.status === 'connected') {
                        this.markConnected(false);
                    }

                    return true;
                }

                if(this.mediaProvider === 'agora' && ['offer', 'answer', 'ice', 'candidate'].includes(data.signal_type)) {
                    return false;
                }

                if(data.signal_type === 'offer') {
                    this.runPeerSetupInBackground({
                        callUuid: this.call?.call_uuid,
                        taskKey: 'remote-offer',
                        delayMs: peerSetupDrainDelayMs,
                        onErrorMessage: 'Unable to connect audio call.',
                        afterSetup: async () => {
                            await this.peer?.handleOffer(data.signal || {}, this.call?.media_type || 'audio');
                            this.markConnecting();
                        }
                    });
                }
                else if(data.signal_type === 'answer') {
                    this.runPeerSetupInBackground({
                        callUuid: this.call?.call_uuid,
                        taskKey: 'remote-answer',
                        delayMs: peerSetupDrainDelayMs,
                        onErrorMessage: 'Unable to connect audio call.',
                        afterSetup: async () => {
                            await this.peer?.handleAnswer(data.signal || {});
                            this.markConnecting();
                        }
                    });
                }
                else if(['ice', 'candidate'].includes(data.signal_type)) {
                    this.queueIceSignalDrain(data.signal || {});
                }
                else if(data.signal_type === 'connected') {
                    if(this.mediaProvider !== 'agora' || call.status === 'connected') {
                        this.setCall(call, {
                            status: call.status || this.status
                        });
                        this.markConnected(false);
                    }
                }
                else if(data.signal_type === 'mute') {
                    this.remoteMuted = data.signal?.muted === true;
                    this.noteCallEngineActivity();
                    this.syncRemoteAudioWatchdog();
                    this.syncDegradedConnectionTimeout();

                    if(! this.remoteMuted) {
                        Promise.resolve(this.peer?.refreshRemoteAudio?.()).catch(() => {});
                    }
                }
                else if(data.signal_type === 'ready' && this.call?.initiator_id === this.currentUserId) {
                    this.runPeerSetupInBackground({
                        callUuid: this.call?.call_uuid,
                        taskKey: 'ready-offer',
                        delayMs: peerSetupDrainDelayMs,
                        onErrorMessage: 'Unable to connect audio call.',
                        afterSetup: async () => {
                            if(this.mediaProvider !== 'agora') {
                                await this.createOffer();
                            }
                        }
                    });
                }
            }
            catch(error) {
                if(error.__zulorsSilentCallToast) {
                    return false;
                }

                this.error = error.message || 'Unable to connect audio call.';
                await this.endCall();
            }
        },
        setupPeer: async function() {
            if(this.peer) {
                return this.peer;
            }

            if(this.peerSetupPromise) {
                return this.peerSetupPromise;
            }

            this.peerSetupPromise = this.createPeerSession();

            try {
                return await this.peerSetupPromise;
            }
            finally {
                this.peerSetupPromise = null;
            }
        },
        createPeerSession: async function() {
            const callUuid = this.call?.call_uuid;
            const setupAttempt = this.mediaSetupAttempt + 1;
            let peer = null;
            const isCurrentSetup = () => {
                return Boolean(
                    callUuid
                    && this.call?.call_uuid === callUuid
                    && this.mediaSetupAttempt === setupAttempt
                    && ! this.isFinal
                    && this.finalizingCallUuid !== callUuid
                );
            };
            const assertCurrentSetup = () => {
                if(isCurrentSetup()) {
                    return;
                }

                try {
                    peer?.close?.();
                }
                catch(error) {}

                throw makeSilentCallError('Call setup was cancelled.');
            };

            this.mediaSetupAttempt = setupAttempt;
            await this.yieldToUiFrame();
            await this.ensureMicrophonePermission();
            assertCurrentSetup();

            const mediaSession = await this.resolveMediaSession();
            assertCurrentSetup();
            await this.yieldToUiFrame();

            const isAgora = mediaSession?.provider === 'agora';
            const useNativeAgora = isAgora && isNativeAgoraAudioCallSupported();
            const callbacks = {
                onSignal: (signalType, signal) => {
                    if(this.mediaProvider !== 'agora') {
                        if(['ice', 'candidate'].includes(signalType)) {
                            this.queueOutgoingIceSignal(signal);

                            return;
                        }

                        this.sendSignal(signalType, signal).catch(() => {});
                    }
                },
                onLocalStream: (stream) => {
                    this.noteCallEngineActivity();
                    this.localStream = markRaw(stream);
                },
                onRemoteStream: (stream) => {
                    this.noteCallEngineActivity();
                    const hadRemoteStream = Boolean(this.remoteStream);
                    this.remoteStream = markRaw(stream);

                    if(stream && ! hadRemoteStream) {
                        const arrivedAtMs = Date.now();
                        const firstArrival = ! this.firstRemoteAudioAtMs;

                        if(firstArrival) {
                            this.firstRemoteAudioAtMs = arrivedAtMs;
                        }
                        this.measureAnswerMediaReady();

                        if(this.mediaReadyAtMs) {
                            this.queueCallMediaEvent(firstArrival ? 'remote_audio_arrived' : 'remote_audio_recovered', arrivedAtMs);
                        }
                    }

                    if(! stream) {
                        if(hadRemoteStream) {
                            this.queueCallMediaEvent('remote_audio_lost');
                        }

                        this.applyRemoteAudioHealth({
                            live: false,
                            reason: 'remote_stream_missing'
                        });
                    }
                    this.syncRemoteAudioWatchdog();
                    this.syncDegradedConnectionTimeout();
                    this.requestHeartbeatFlush(stream ? 'remote_audio_gained' : 'remote_audio_lost', {
                        immediate: true
                    });
                },
                onNativeRemoteAudioState: (connected) => {
                    this.noteCallEngineActivity();
                    const wasConnected = this.nativeRemoteAudioConnected;
                    this.nativeRemoteAudioConnected = Boolean(connected);

                    if(connected && ! wasConnected) {
                        const arrivedAtMs = Date.now();
                        const firstArrival = ! this.firstRemoteAudioAtMs;

                        if(firstArrival) {
                            this.firstRemoteAudioAtMs = arrivedAtMs;
                        }
                        this.measureAnswerMediaReady();

                        if(this.mediaReadyAtMs) {
                            this.queueCallMediaEvent(firstArrival ? 'remote_audio_arrived' : 'remote_audio_recovered', arrivedAtMs);
                        }
                    }
                    else if(! connected && wasConnected) {
                        this.queueCallMediaEvent('remote_audio_lost');
                    }

                    this.applyRemoteAudioHealth({
                        live: connected === true,
                        reason: connected === true ? 'native_remote_audio_connected' : 'native_remote_audio_stale'
                    });
                    this.syncRemoteAudioWatchdog();
                    this.syncDegradedConnectionTimeout();
                    this.requestHeartbeatFlush(connected ? 'remote_audio_gained' : 'remote_audio_lost', {
                        immediate: true
                    });
                },
                onRemoteAudioHealth: (health) => {
                    this.applyRemoteAudioHealth(health);
                },
                onAudioPlaybackBlocked: () => {
                    this.audioPlaybackBlocked = true;
                    this.syncRemoteAudioWatchdog();
                    this.syncDegradedConnectionTimeout();
                },
                onAudioPlaybackResumed: () => {
                    this.audioPlaybackBlocked = false;
                    this.syncRemoteAudioWatchdog();
                    this.syncDegradedConnectionTimeout();
                },
                onConnected: () => {
                    if(this.mediaProvider !== 'agora') {
                        this.markConnected(true);
                    }
                },
                onStateChange: (state) => {
                    this.noteCallEngineActivity();
                    if(state === 'connected' && this.mediaProvider === 'agora') {
                        this.reconcileActiveCall({
                            setupIfNeeded: false
                        }).catch(() => {});

                        return;
                    }

                    if(['failed'].includes(state)) {
                        this.error = 'Audio connection was interrupted.';
                    }
                },
                onQualityStats: (stats) => {
                    this.handleQualityStats(stats);
                },
                onReconnectState: (state) => {
                    this.handleReconnectState(state);
                },
                onNativeRouteChange: (route) => {
                    this.noteCallEngineActivity();
                    const nextRoute = String(route || 'unknown');
                    const routeChanged = nextRoute !== this.nativeAudioRoute;
                    this.nativeAudioRoute = nextRoute;

                    if(routeChanged && this.mediaReadyAtMs) {
                        this.queueCallMediaEvent('route_changed');
                    }

                    this.requestHeartbeatFlush('route_change', {
                        immediate: true
                    });
                }
            };

            this.mediaSession = mediaSession;
            this.mediaProvider = isAgora ? 'agora' : 'webrtc';
            this.callEngine = useNativeAgora ? 'android-native' : 'web';
            this.nativeRemoteAudioConnected = false;
            this.nativeAudioRoute = 'earpiece';

            if(useNativeAgora) {
                peer = createNativeAgoraAudioCallPeer(callbacks, {
                    mediaSession: mediaSession,
                    refreshMediaSession: () => this.resolveMediaSession(true),
                    callId: this.call?.call_uuid || null
                });
            }
            else if(isAgora) {
                peer = createAgoraAudioCallPeer(callbacks, {
                    mediaSession: mediaSession,
                    refreshMediaSession: () => this.resolveMediaSession(true)
                });
            }
            else {
                const iceServers = await this.resolveIceServers();

                peer = createAudioCallPeer(callbacks, {
                    iceServers: iceServers
                });
            }

            this.peer = markRaw(peer);

            try {
                await this.yieldToUiFrame();
                const mediaReadyDetails = await this.peer.ensurePeerConnection(this.call?.media_type || 'audio');
                assertCurrentSetup();
                this.mediaReadyAtMs = Date.now();
                this.measureAnswerMediaReady();

                if(this.firstRemoteAudioAtMs) {
                    this.queueCallMediaEvent('remote_audio_arrived', this.firstRemoteAudioAtMs);
                }

                this.enterNativeAudioMode();

                if(isAgora) {
                    await this.sendMediaReadySignal(mediaReadyDetails || {});
                }
            }
            catch(error) {
                try {
                    peer?.close?.();
                }
                catch(closeError) {}

                if(this.peer === peer) {
                    this.peer = null;
                }

                throw error;
            }

            return this.peer;
        },
        sendMediaReadySignal: async function(mediaReadyDetails = {}) {
            if(this.mediaReadySent || ! this.call?.call_uuid || this.mediaProvider !== 'agora') {
                return false;
            }

            this.mediaReadySent = true;

            try {
                await this.sendSignal('ready', {
                    provider: 'agora',
                    channel_join_duration_ms: Number(mediaReadyDetails.channel_join_duration_ms || 0),
                    local_audio_publish_duration_ms: Number(mediaReadyDetails.local_audio_publish_duration_ms || 0),
                });

                return true;
            }
            catch(error) {
                this.mediaReadySent = false;

                return false;
            }
        },
        queueCallMediaEvent: function(event, occurredAtMs = Date.now()) {
            if(this.mediaProvider !== 'agora' || ! this.call?.call_uuid || ! this.mediaReadyAtMs) {
                return false;
            }

            const normalizedEvent = String(event || '');

            if(! [
                'remote_audio_arrived',
                'remote_audio_lost',
                'remote_audio_recovered',
                'route_changed'
            ].includes(normalizedEvent)) {
                return false;
            }

            const route = this.nativeAudioRoute || (this.speakerEnabled ? 'speaker' : 'browser');
            const timestamp = Number(occurredAtMs);

            this.pendingCallMediaEvents.push({
                id: this.nextCallMediaEventId++,
                event: normalizedEvent,
                elapsed_ms: Number.isFinite(timestamp)
                    ? Math.max(0, Math.min(120000, Math.round(timestamp - this.mediaReadyAtMs)))
                    : 0,
                route: route
            });
            this.pendingCallMediaEvents = this.pendingCallMediaEvents.slice(-20);
            this.requestHeartbeatFlush(normalizedEvent, {
                immediate: true
            });

            return true;
        },
        createOffer: async function() {
            if(this.mediaProvider === 'agora') {
                this.markConnecting();

                return true;
            }

            if(this.offerSent) {
                return false;
            }

            try {
                this.offerSent = true;
                await this.peer?.createOffer(this.call?.media_type || 'audio');
                this.markConnecting();
            }
            catch(error) {
                this.offerSent = false;
                throw error;
            }
        },
        markConnecting: function() {
            if(this.status === 'connected' || this.isFinal || ! this.call?.call_uuid) {
                return;
            }

            this.status = 'connecting';
            this.stopRingingFeedback();
            this.stopRemoteAudioWatchdog();
            this.stopDegradedConnectionTimeoutTimer();
            this.startConnectionTimeoutTimer();
            this.startConnectingSyncTimer();
        },
        measureAnswerMediaReady: function() {
            if (!this.answerStartedAtMs || !this.mediaReadyAtMs || !this.firstRemoteAudioAtMs) return;
            queueMetric('call_answer_media_path_ready',
                Math.max(0, Math.max(this.mediaReadyAtMs, this.firstRemoteAudioAtMs) - this.answerStartedAtMs),
                { category: 'calls' });
            this.answerStartedAtMs = 0;
        },
        markConnected: function(shouldNotify = true) {
            if(! this.call?.call_uuid || this.isFinal || this.finalizingCallUuid === this.call.call_uuid) {
                return;
            }

            if(this.mediaProvider === 'agora' && this.call.status !== 'connected') {
                return;
            }

            this.noteCallEngineActivity();
            this.status = 'connected';
            this.networkState = 'stable';
            this.qualityNotice = '';
            this.stopRingingFeedback();
            this.stopRingTimeoutTimer();
            this.stopConnectionTimeoutTimer();
            this.stopConnectingSyncTimer();
            this.stopReconnectTimeoutTimer();
            this.startHeartbeatTimer();
            this.startDurationTimer();
            this.syncRemoteOutputVolume();
            this.syncRemoteAudioWatchdog();
            this.syncDegradedConnectionTimeout();
            this.requestHeartbeatFlush('connected', {
                immediate: true
            });

            if(shouldNotify && this.mediaProvider !== 'agora' && ! this.connectedSignalSent) {
                this.connectedSignalSent = true;
                this.sendSignal('connected', {}).catch(() => {});
            }
        },
        handleQualityStats: function(stats = {}) {
            if(! this.call?.call_uuid || ! this.isActive) {
                return false;
            }

            this.noteCallEngineActivity();

            if(
                stats.remote_audio_live !== undefined
                || stats.remote_audio_last_active_at !== undefined
                || stats.last_active_at !== undefined
                || stats.reason === 'zero_progress'
            ) {
                this.applyRemoteAudioHealth(stats);
            }

            const networkQuality = stats.network_quality || 'unknown';

            this.networkState = networkQuality === 'good' ? 'stable' : networkQuality;
            this.qualityNotice = this.qualityNoticeFor(networkQuality);
            this.syncRemoteAudioWatchdog();
            this.syncDegradedConnectionTimeout();

            const now = Date.now();
            const signature = [
                networkQuality,
                stats.issue || '',
                stats.connection_state || '',
                stats.ice_connection_state || ''
            ].join(':');
            const urgent = ['poor', 'reconnecting'].includes(networkQuality) || stats.issue;

            if(! urgent && now - this.lastQualityReportAt < qualityReportThrottleMs) {
                return true;
            }

            if(urgent && signature === this.lastQualitySignature && now - this.lastQualityReportAt < qualityReportThrottleMs) {
                return true;
            }

            this.lastQualityReportAt = now;
            this.lastQualitySignature = signature;
            this.sendQualityReport(stats).catch(() => {});
            this.requestHeartbeatFlush('quality');

            return true;
        },
        handleReconnectState: function(state = 'stable') {
            this.noteCallEngineActivity();

            if(state === 'stable') {
                if(this.reconnectStartedAtMs) {
                    queueMetric('call_transport_recovery', Date.now() - this.reconnectStartedAtMs, { category: 'calls' });
                    this.reconnectStartedAtMs = 0;
                }
                this.stopReconnectTimeoutTimer();
                this.networkState = 'stable';
                this.qualityNotice = '';
                this.syncRemoteAudioWatchdog();
                this.syncDegradedConnectionTimeout();
                this.requestHeartbeatFlush('reconnect_recovered', {
                    immediate: true
                });

                return true;
            }

            if(state === 'reconnecting') {
                if(this.networkState !== 'reconnecting') {
                    this.reconnectCount += 1;
                    this.reconnectStartedAtMs = Date.now();
                }

                this.networkState = 'reconnecting';
                this.qualityNotice = 'Reconnecting...';
                this.startReconnectTimeoutTimer();
                this.syncRemoteAudioWatchdog();
                this.syncDegradedConnectionTimeout();
                this.requestHeartbeatFlush('reconnecting', {
                    immediate: true
                });

                return true;
            }

            if(state === 'failed') {
                if(this.mediaProvider === 'agora' && this.isActive) {
                    if(this.networkState !== 'reconnecting') {
                        this.reconnectCount += 1;
                        this.reconnectStartedAtMs = Date.now();
                    }

                    this.networkState = 'reconnecting';
                    this.qualityNotice = 'Reconnecting...';
                    this.error = 'Audio connection is reconnecting.';
                    this.startReconnectTimeoutTimer();
                    this.syncRemoteAudioWatchdog();
                    this.syncDegradedConnectionTimeout();
                    this.requestHeartbeatFlush('reconnecting', {
                        immediate: true
                    });
                    this.sendQualityReport({
                        network_quality: 'reconnecting',
                        issue: 'agora_recoverable_failure',
                        connection_state: 'reconnecting',
                        ice_connection_state: 'reconnecting'
                    }).catch(() => {});

                    return true;
                }

                this.stopReconnectTimeoutTimer();

                if(this.isActive) {
                    this.error = 'Audio connection was lost.';
                    this.endCall('connection_lost');
                }
            }

            return true;
        },
        qualityNoticeFor: function(networkQuality) {
            if(networkQuality === 'weak') {
                return 'Weak network';
            }

            if(networkQuality === 'poor') {
                return 'Poor connection';
            }

            if(networkQuality === 'reconnecting') {
                return 'Reconnecting...';
            }

            return '';
        },
        sendQualityReport: async function(stats = {}) {
            if(! this.call?.call_uuid || this.isFinal || this.finalizingCallUuid === this.call.call_uuid) {
                return false;
            }

            try {
                await colibriAPI().messenger().with({
                    ...stats,
                    call_engine: this.callEngine,
                    media_provider: this.mediaProvider,
                    route: stats.route || this.nativeAudioRoute || (this.speakerEnabled ? 'speaker' : 'browser'),
                    speaker_enabled: stats.speaker_enabled ?? this.speakerEnabled,
                    muted: stats.muted ?? this.isMuted,
                    reconnect_count: this.reconnectCount,
                    agora_uid: stats.agora_uid || this.mediaSession?.uid || null,
                    agora_channel: stats.agora_channel || this.mediaSession?.channel || this.activeChannel || null,
                    device_model: stats.device_model || browserDeviceLabel()
                })
                    .sendTo(`calls/${this.call.call_uuid}/quality`);

                return true;
            }
            catch(error) {
                if([404, 410].includes(getErrorStatus(error))) {
                    this.finishCall('failed', 0);
                }

                return false;
            }
        },
        noteCallEngineActivity: function(timestampMs = Date.now()) {
            const nextTimestamp = Number(timestampMs);

            if(Number.isFinite(nextTimestamp) && nextTimestamp > 0) {
                this.lastEngineActivityAtMs = nextTimestamp;
            }
        },
        normalizeHealthTimestampMs: function(value) {
            if(typeof value === 'number' && Number.isFinite(value) && value > 0) {
                return value;
            }

            if(typeof value === 'string' && value.trim() !== '') {
                const parsed = Date.parse(value);

                return Number.isFinite(parsed) && parsed > 0
                    ? parsed
                    : 0;
            }

            return 0;
        },
        applyRemoteAudioHealth: function(health = {}) {
            const previousLive = this.remoteAudioLive === true;
            const nextLive = health.live === true || health.remote_audio_live === true;
            const lastActiveAtMs = Math.max(
                this.normalizeHealthTimestampMs(health.last_active_at_ms),
                this.normalizeHealthTimestampMs(health.last_active_at),
                this.normalizeHealthTimestampMs(health.remote_audio_last_active_at_ms),
                this.normalizeHealthTimestampMs(health.remote_audio_last_active_at),
                nextLive ? Date.now() : 0
            );

            this.remoteAudioLive = nextLive;

            if(lastActiveAtMs > 0) {
                this.remoteAudioLastActiveAtMs = lastActiveAtMs;
                this.noteCallEngineActivity(lastActiveAtMs);
            }

            this.remoteAudioHealthReason = String(
                health.reason
                || health.issue
                || (nextLive ? 'remote_audio_live' : 'remote_audio_stale')
            );

            if(previousLive !== nextLive && this.status === 'connected') {
                this.requestHeartbeatFlush(nextLive ? 'remote_audio_gained' : 'remote_audio_lost', {
                    immediate: true
                });
            }

            this.syncRemoteAudioWatchdog();
            this.syncDegradedConnectionTimeout();
        },
        resolveAppVisibility: function(fallback = 'visible') {
            if(typeof document === 'undefined') {
                return fallback;
            }

            if(document.visibilityState === 'hidden' || document.hidden) {
                return 'hidden';
            }

            return 'visible';
        },
        buildHeartbeatPayload: function() {
            const route = this.nativeAudioRoute || (this.speakerEnabled ? 'speaker' : 'browser');

            return {
                status: this.status,
                media_provider: this.mediaProvider,
                network_state: this.networkState,
                call_engine: this.callEngine,
                route: route,
                speaker_enabled: this.speakerEnabled,
                muted: this.isMuted,
                reconnect_count: this.reconnectCount,
                remote_audio_live: this.hasLiveRemoteAudio(),
                media_events: this.pendingCallMediaEvents.slice(0, 10).map(({ id, ...event }) => event),
                engine_activity_at: this.lastEngineActivityAtMs > 0
                    ? new Date(this.lastEngineActivityAtMs).toISOString()
                    : null,
                app_visibility: this.appVisibility || this.resolveAppVisibility()
            };
        },
        handleHeartbeatVisibilityChange: function(visibility = null) {
            const nextVisibility = visibility || this.resolveAppVisibility(this.appVisibility || 'visible');

            this.appVisibility = nextVisibility;

            if(this.status === 'connected') {
                this.requestHeartbeatFlush('app_visibility', {
                    immediate: true
                });
            }
        },
        startHeartbeatEnvironmentListeners: function() {
            if(typeof window === 'undefined' || this.heartbeatVisibilityHandler) {
                return;
            }

            this.appVisibility = this.resolveAppVisibility(this.appVisibility || 'visible');
            this.heartbeatVisibilityHandler = () => {
                this.handleHeartbeatVisibilityChange();
            };
            this.heartbeatFocusHandler = () => {
                this.handleHeartbeatVisibilityChange('visible');
            };
            this.heartbeatPageHideHandler = () => {
                this.handleHeartbeatVisibilityChange('hidden');
            };
            this.heartbeatPageShowHandler = () => {
                this.handleHeartbeatVisibilityChange('visible');
            };

            if(typeof document !== 'undefined') {
                document.addEventListener('visibilitychange', this.heartbeatVisibilityHandler);
            }
            window.addEventListener('focus', this.heartbeatFocusHandler);
            window.addEventListener('blur', this.heartbeatVisibilityHandler);
            window.addEventListener('pagehide', this.heartbeatPageHideHandler);
            window.addEventListener('pageshow', this.heartbeatPageShowHandler);
            window.addEventListener('zulors:app-resume', this.heartbeatPageShowHandler);
        },
        stopHeartbeatEnvironmentListeners: function() {
            if(typeof window === 'undefined' || ! this.heartbeatVisibilityHandler) {
                this.heartbeatVisibilityHandler = null;
                this.heartbeatFocusHandler = null;
                this.heartbeatPageHideHandler = null;
                this.heartbeatPageShowHandler = null;

                return;
            }

            if(typeof document !== 'undefined') {
                document.removeEventListener('visibilitychange', this.heartbeatVisibilityHandler);
            }
            window.removeEventListener('focus', this.heartbeatFocusHandler);
            window.removeEventListener('blur', this.heartbeatVisibilityHandler);
            window.removeEventListener('pagehide', this.heartbeatPageHideHandler);
            window.removeEventListener('pageshow', this.heartbeatPageShowHandler);
            window.removeEventListener('zulors:app-resume', this.heartbeatPageShowHandler);
            this.heartbeatVisibilityHandler = null;
            this.heartbeatFocusHandler = null;
            this.heartbeatPageHideHandler = null;
            this.heartbeatPageShowHandler = null;
        },
        requestHeartbeatFlush: function(reason = 'event', options = {}) {
            if(! this.call?.call_uuid || this.status !== 'connected' || ! this.isActive || this.isFinal || this.finalizingCallUuid === this.call.call_uuid) {
                return false;
            }

            this.pendingHeartbeatFlush = true;

            if(typeof window === 'undefined') {
                if(! this.heartbeatInFlight) {
                    this.sendHeartbeat().catch(() => {});
                }

                return true;
            }

            if(this.heartbeatFlushTimer) {
                return true;
            }

            const delayMs = options.immediate === true ? 0 : 150;

            this.heartbeatFlushTimer = window.setTimeout(() => {
                this.heartbeatFlushTimer = null;

                if(! this.pendingHeartbeatFlush || this.heartbeatInFlight) {
                    return;
                }

                this.pendingHeartbeatFlush = false;
                this.sendHeartbeat().catch(() => {});
            }, delayMs);

            return true;
        },
        sendHeartbeat: async function() {
            if(this.heartbeatInFlight || ! this.call?.call_uuid || this.status !== 'connected' || ! this.isActive || this.isFinal || this.finalizingCallUuid === this.call.call_uuid) {
                return false;
            }

            this.heartbeatInFlight = true;

            try {
                const heartbeatPayload = this.buildHeartbeatPayload();
                const sentEventIds = this.pendingCallMediaEvents
                    .slice(0, heartbeatPayload.media_events.length)
                    .map((event) => event.id);
                const response = await colibriAPI().messenger()
                    .with(heartbeatPayload)
                    .sendTo(`calls/${this.call.call_uuid}/heartbeat`);
                const call = response.data?.data?.call;

                if(sentEventIds.length) {
                    const sentIds = new Set(sentEventIds);
                    this.pendingCallMediaEvents = this.pendingCallMediaEvents.filter((event) => ! sentIds.has(event.id));
                }

                if(call?.call_uuid === this.call?.call_uuid) {
                    this.setCall(call, {
                        status: call.status || this.status
                    });

                    if(call.status === 'connected' && this.status !== 'connected') {
                        this.markConnected(false);
                    }
                }

                return true;
            }
            catch(error) {
                if([404, 410].includes(getErrorStatus(error))) {
                    this.finishCall('failed');
                }

                return false;
            }
            finally {
                this.heartbeatInFlight = false;

                if(this.pendingHeartbeatFlush && this.status === 'connected' && ! this.isFinal) {
                    this.requestHeartbeatFlush('pending', {
                        immediate: true
                    });
                }
            }
        },
        resolveIceServers: async function() {
            const now = Date.now();

            if(Array.isArray(this.iceServers) && this.iceServers.length && (! this.iceServersExpiresAt || now < this.iceServersExpiresAt - iceServerRefreshSkewMs)) {
                return this.iceServers;
            }

            try {
                const response = await colibriAPI().messenger().getFrom('calls/ice-servers');
                const payload = response.data?.data || {};
                const servers = Array.isArray(payload.ice_servers) ? payload.ice_servers : [];
                const expiresAt = Date.parse(payload.expires_at || '');

                if(servers.length) {
                    this.iceServers = servers;
                    this.iceServersExpiresAt = Number.isFinite(expiresAt) ? expiresAt : 0;

                    return servers;
                }
            }
            catch(error) {}

            return null;
        },
        resolveMediaSession: async function(force = false) {
            if(! this.call?.call_uuid) {
                return {
                    provider: 'webrtc'
                };
            }

            const expiresAt = Date.parse(this.mediaSession?.expires_at || '');

            if(! force && this.mediaSession?.provider === 'agora' && Number.isFinite(expiresAt) && expiresAt > Date.now() + iceServerRefreshSkewMs) {
                return this.mediaSession;
            }

            if(! force && this.mediaSession?.provider === 'webrtc') {
                return this.mediaSession;
            }

            try {
                const response = await colibriAPI().messenger().getFrom(`calls/${this.call.call_uuid}/media-token`);
                const mediaSession = response.data?.data?.media || {};

                if(mediaSession?.provider === 'agora') {
                    this.mediaSession = mediaSession;

                    return mediaSession;
                }

                if(mediaSession?.provider === 'webrtc') {
                    this.mediaSession = mediaSession;

                    return mediaSession;
                }

                throw new Error('The server did not select a supported call media provider.');
            }
            catch(error) {
                throw error;
            }
        },
        ensureMicrophonePermission: async function() {
            const bridge = this.getNativeCallBridge();

            if(! bridge) {
                return true;
            }

            if(typeof bridge.hasAudioPermission === 'function') {
                try {
                    if(bridge.hasAudioPermission()) {
                        return true;
                    }
                }
                catch(error) {}
            }

            if(typeof bridge.requestAudioPermission !== 'function' || typeof window === 'undefined') {
                return true;
            }

            if(this.microphonePermissionPromise) {
                return this.microphonePermissionPromise;
            }

            this.microphonePermissionPromise = new Promise((resolve, reject) => {
                let settled = false;
                let timeout = null;
                let permissionPoll = null;

                const cleanup = () => {
                    settled = true;

                    if(timeout) {
                        window.clearTimeout(timeout);
                        timeout = null;
                    }

                    if(permissionPoll) {
                        window.clearInterval(permissionPoll);
                        permissionPoll = null;
                    }

                    window.removeEventListener(nativeAudioPermissionEventName, handlePermissionResult);
                    this.microphonePermissionPromise = null;
                };

                const hasPermissionNow = () => {
                    try {
                        return typeof bridge.hasAudioPermission === 'function' && bridge.hasAudioPermission();
                    }
                    catch(error) {
                        return false;
                    }
                };

                const resolveIfGranted = () => {
                    if(settled) {
                        return false;
                    }

                    if(! hasPermissionNow()) {
                        return false;
                    }

                    cleanup();
                    resolve(true);

                    return true;
                };

                const handlePermissionResult = (event) => {
                    if(settled) {
                        return;
                    }

                    const granted = event?.detail?.granted === true;

                    if(granted || hasPermissionNow()) {
                        cleanup();
                        resolve(true);

                        return;
                    }

                    cleanup();
                    reject(new Error('Microphone permission is blocked. Allow microphone access and try again.'));
                };

                window.addEventListener(nativeAudioPermissionEventName, handlePermissionResult);
                permissionPoll = window.setInterval(() => {
                    resolveIfGranted();
                }, nativeAudioPermissionPollIntervalMs);

                window.setTimeout(() => {
                    try {
                        bridge.requestAudioPermission();

                        if(resolveIfGranted()) {
                            return;
                        }
                    }
                    catch(error) {
                        cleanup();
                        reject(new Error('Unable to request microphone permission right now.'));
                    }
                }, 0);

                timeout = window.setTimeout(() => {
                    if(resolveIfGranted()) {
                        return;
                    }

                    cleanup();
                    reject(new Error('Microphone permission request timed out. Allow microphone access and try again.'));
                }, nativeAudioPermissionTimeoutMs);
            });

            return this.microphonePermissionPromise;
        },
        reconcileActiveCall: async function(options = {}) {
            if(! this.call?.call_uuid || this.isFinal || this.finalizingCallUuid === this.call.call_uuid || this.syncingCurrentCall) {
                return false;
            }

            this.syncingCurrentCall = true;

            try {
                const response = await colibriAPI().messenger().getFrom(`calls/${this.call.call_uuid}`);
                const call = response.data?.data?.call;

                if(! call?.call_uuid || ! this.isCurrentCall(call)) {
                    return false;
                }

                this.setCall(call, {
                    direction: this.direction || (call.receiver_id === this.currentUserId ? 'incoming' : 'outgoing'),
                    status: call.status || this.status
                });
                this.attachRealtimeChannel(call.chat_id);

                if(finalStatuses.includes(call.status)) {
                    this.finishCall(call.status, 0);

                    return true;
                }

                if(call.status === 'connected') {
                    this.markConnected(false);
                }
                else if(['accepted', 'connecting'].includes(call.status)) {
                    this.markConnecting();
                }

                if(options.setupIfNeeded && this.peer && this.mediaProvider === 'agora' && ! this.remoteStream && ['accepted', 'connecting', 'connected'].includes(call.status)) {
                    try {
                        await this.peer.refreshRemoteAudio?.();
                    }
                    catch(error) {}
                }

                if(
                    options.setupIfNeeded
                    && ['accepted', 'connecting', 'connected'].includes(call.status)
                    && ! this.peer
                    && ! this.peerSetupPromise
                    && ! this.isAnswering
                    && ! this.peerSetupDraining
                ) {
                    this.runPeerSetupInBackground({
                        callUuid: call.call_uuid,
                        taskKey: 'reconcile-setup',
                        delayMs: reconnectPeerSetupDrainDelayMs,
                        onErrorMessage: 'Unable to recover audio call.',
                        afterSetup: async () => {
                            if(call.status === 'connected') {
                                this.markConnected(false);
                            }
                            else if(this.mediaProvider === 'agora') {
                                this.markConnecting();
                            }
                        }
                    });
                }

                return true;
            }
            catch(error) {
                if([404, 410].includes(getErrorStatus(error))) {
                    this.finishCall('failed', 0);
                }

                return false;
            }
            finally {
                this.syncingCurrentCall = false;
            }
        },
        toggleMute: function() {
            this.isMuted = ! this.isMuted;
            this.noteCallEngineActivity();
            this.requestHeartbeatFlush('mute_toggle', {
                immediate: true
            });

            try {
                Promise.resolve(this.peer?.setMuted?.(this.isMuted)).catch(() => {});
                this.sendSignal('mute', {
                    muted: this.isMuted
                }, {
                    syncCallState: false
                }).catch(() => {});
            }
            catch(error) {}
        },
        toggleSpeaker: function() {
            this.speakerEnabled = ! this.speakerEnabled;
            this.noteCallEngineActivity();

            if(this.mediaProvider === 'agora' && this.callEngine !== 'android-native' && this.mediaReadyAtMs) {
                this.queueCallMediaEvent('route_changed');
            }

            this.requestHeartbeatFlush('speaker_toggle', {
                immediate: true
            });

            try {
                this.quietRemoteOutputForRouteChange();
                this.setNativeSpeakerEnabled(this.speakerEnabled);
                Promise.resolve(this.peer?.setSpeakerEnabled?.(this.speakerEnabled)).catch(() => {});
            }
            catch(error) {}
        },
        resumeAudioPlayback: async function() {
            if(! this.isActive || ! this.peer?.resumeAudioPlayback) {
                return false;
            }

            const resumed = await this.peer.resumeAudioPlayback();

            if(resumed) {
                this.audioPlaybackBlocked = false;
            }

            return resumed;
        },
        markAudioPlaybackBlocked: function() {
            this.audioPlaybackBlocked = true;
            this.syncRemoteAudioWatchdog();
            this.syncDegradedConnectionTimeout();
        },
        clearAudioPlaybackBlocked: function() {
            this.audioPlaybackBlocked = false;
            this.syncRemoteAudioWatchdog();
            this.syncDegradedConnectionTimeout();
        },
        getTargetRemoteOutputVolume: function() {
            if(this.audioRouteSettling) {
                return 0;
            }

            return this.speakerEnabled ? browserCallSpeakerVolume : getDefaultBrowserQuietVolume();
        },
        minimize: function() {
            this.minimized = true;
        },
        expand: function() {
            this.minimized = false;
        },
        setCall: function(call, options = {}) {
            const normalizedCall = normalizeCallPayload(call);
            const sameCall = Boolean(this.call?.call_uuid && normalizedCall?.call_uuid === this.call.call_uuid);
            const nextStatus = options.status || normalizedCall.status || this.status;

            this.call = normalizedCall;
            this.direction = options.direction || this.direction;
            this.status = sameCall && this.status === 'connected' && connectingStatuses.includes(nextStatus)
                ? 'connected'
                : nextStatus;

            if(! sameCall) {
                this.reconnectCount = 0;
                this.answerStartedAtMs = 0;
                this.reconnectStartedAtMs = 0;
            }

            this.error = '';
            if(! sameCall) {
                this.remoteMuted = false;
                this.audioPlaybackBlocked = false;
            }
            this.syncCallSideEffects();
        },
        finishCall: function(status = 'ended', resetDelay = 900) {
            if(this.resetTimer) {
                window.clearTimeout(this.resetTimer);
                this.resetTimer = null;
            }

            this.status = status;
            this.stopRingingFeedback();
            this.stopRingTimeoutTimer();
            this.stopConnectionTimeoutTimer();
            this.stopRemoteAudioWatchdog();
            this.stopDegradedConnectionTimeoutTimer();
            this.stopReconnectTimeoutTimer();
            this.stopHeartbeatTimer();
            this.stopConnectingSyncTimer();
            this.isAnswering = false;
            this.pendingPeerSetupTasks = [];
            this.peerSetupDrainScheduled = false;
            this.peerSetupDraining = false;
            this.pendingIceSignals = [];
            this.iceSignalDrainScheduled = false;
            this.pendingOutgoingIceSignals = [];
            this.outgoingIceSignalDrainScheduled = false;
            this.outgoingIceSignalInFlight = false;
            this.syncingCurrentCall = false;
            this.cleanupMediaSession();
            this.stopDurationTimer();
            this.detachRealtimeChannel();

            this.resetTimer = window.setTimeout(() => {
                if(this.isFinal || this.status === status) {
                    this.reset();
                }
            }, resetDelay);
        },
        reset: function() {
            if(this.resetTimer) {
                window.clearTimeout(this.resetTimer);
                this.resetTimer = null;
            }

            this.stopRingingFeedback();
            this.stopRingTimeoutTimer();
            this.stopConnectionTimeoutTimer();
            this.stopRemoteAudioWatchdog();
            this.stopDegradedConnectionTimeoutTimer();
            this.stopReconnectTimeoutTimer();
            this.stopHeartbeatTimer();
            this.stopConnectingSyncTimer();
            this.stopDurationTimer();
            this.stopStartCooldown();
            this.stopAudioRouteSettling();
            this.cleanupMediaSession();
            this.detachRealtimeChannel();

            this.call = null;
            this.direction = null;
            this.status = 'idle';
            this.error = '';
            this.minimized = false;
            this.isMuted = false;
            this.remoteMuted = false;
            this.audioPlaybackBlocked = false;
            this.speakerEnabled = false;
            this.localStream = null;
            this.remoteStream = null;
            this.peer = null;
            this.peerSetupPromise = null;
            this.mediaProvider = 'webrtc';
            this.callEngine = 'web';
            this.mediaSession = null;
            this.offerSent = false;
            this.mediaReadySent = false;
            this.connectedSignalSent = false;
            this.isAnswering = false;
            this.durationSeconds = 0;
            this.ringSecondsRemaining = 0;
            this.networkState = 'stable';
            this.qualityNotice = '';
            this.lastQualityReportAt = 0;
            this.lastQualitySignature = '';
            this.remoteOutputVolumeLevel = getDefaultBrowserQuietVolume();
            this.isStarting = false;
            this.isStartCoolingDown = false;
            this.finalizingCallUuid = null;
            this.mediaSetupAttempt += 1;
            this.heartbeatInFlight = false;
            this.pendingHeartbeatFlush = false;
            this.pendingCallMediaEvents = [];
            this.nextCallMediaEventId = 1;
            this.mediaReadyAtMs = 0;
            this.firstRemoteAudioAtMs = 0;
            this.answerStartedAtMs = 0;
            this.reconnectStartedAtMs = 0;
            this.appVisibility = 'visible';
            this.lastEngineActivityAtMs = 0;
            this.heartbeatVisibilityHandler = null;
            this.heartbeatFocusHandler = null;
            this.heartbeatPageHideHandler = null;
            this.heartbeatPageShowHandler = null;
            this.microphonePermissionPromise = null;
            this.remoteAudioLive = false;
            this.remoteAudioLastActiveAtMs = 0;
            this.remoteAudioHealthReason = '';
            this.nativeRemoteAudioConnected = false;
            this.nativeAudioRoute = 'earpiece';
            this.busyNoticeCallUuids = [];
            this.syncingCurrentCall = false;
            this.pendingPeerSetupTasks = [];
            this.peerSetupDrainScheduled = false;
            this.peerSetupDraining = false;
            this.pendingIceSignals = [];
            this.iceSignalDrainScheduled = false;
            this.pendingOutgoingIceSignals = [];
            this.outgoingIceSignalDrainScheduled = false;
            this.outgoingIceSignalInFlight = false;
        },
        cleanupMediaSession: function() {
            const peer = this.peer;

            this.mediaSetupAttempt += 1;
            this.stopAudioRouteSettling();
            this.stopRemoteAudioWatchdog();
            this.stopDegradedConnectionTimeoutTimer();
            this.peer = null;
            this.peerSetupPromise = null;

            try {
                peer?.close?.();
            }
            catch(error) {}

            this.releaseMediaStream(this.localStream);
            this.releaseMediaStream(this.remoteStream);

            this.localStream = null;
            this.remoteStream = null;
            this.mediaProvider = 'webrtc';
            this.callEngine = 'web';
            this.mediaSession = null;
            this.offerSent = false;
            this.mediaReadySent = false;
            this.connectedSignalSent = false;
            this.remoteAudioLive = false;
            this.remoteAudioLastActiveAtMs = 0;
            this.remoteAudioHealthReason = '';
            this.nativeRemoteAudioConnected = false;
            this.nativeAudioRoute = 'earpiece';
            this.remoteMuted = false;
            this.audioPlaybackBlocked = false;
            this.pendingHeartbeatFlush = false;
            this.pendingCallMediaEvents = [];
            this.mediaReadyAtMs = 0;
            this.firstRemoteAudioAtMs = 0;
            this.lastEngineActivityAtMs = 0;
            this.exitNativeAudioMode();
            this.closeRingToneContext();
        },
        releaseMediaStream: function(stream) {
            stream?.getTracks?.().forEach((track) => {
                try {
                    track.enabled = false;
                    track.stop();
                }
                catch(error) {}
            });
        },
        closeRingToneContext: function() {
            const context = this.ringToneContext;

            this.ringToneContext = null;

            try {
                if(context && context.state !== 'closed') {
                    context.close?.().catch(() => {});
                }
            }
            catch(error) {}
        },
        startCallCooldown: function(durationMs = callStartCooldownMs) {
            this.stopStartCooldown();
            this.isStartCoolingDown = true;
            this.startCooldownTimer = window.setTimeout(() => {
                this.isStartCoolingDown = false;
                this.startCooldownTimer = null;
            }, durationMs);
        },
        stopStartCooldown: function() {
            if(this.startCooldownTimer) {
                window.clearTimeout(this.startCooldownTimer);
                this.startCooldownTimer = null;
            }
        },
        syncCallSideEffects: function() {
            if(this.status === 'ringing') {
                this.stopConnectionTimeoutTimer();
                this.stopRemoteAudioWatchdog();
                this.stopDegradedConnectionTimeoutTimer();
                this.startRingTimeoutTimer();
                this.startRingingFeedback();

                if(this.direction === 'outgoing') {
                    this.startConnectingSyncTimer();
                }
                else {
                    this.stopConnectingSyncTimer();
                }

                return;
            }

            this.stopRingingFeedback();
            this.stopRingTimeoutTimer();

            if(['accepted', 'connecting'].includes(this.status)) {
                this.startConnectionTimeoutTimer();
                this.startConnectingSyncTimer();
                this.stopRemoteAudioWatchdog();
                this.stopDegradedConnectionTimeoutTimer();
            }
            else {
                this.stopConnectionTimeoutTimer();
                this.stopConnectingSyncTimer();
                this.syncRemoteAudioWatchdog();
                this.syncDegradedConnectionTimeout();
            }
        },
        startDurationTimer: function() {
            if(this.durationTimer) {
                return;
            }

            this.durationTimer = window.setInterval(() => {
                this.durationSeconds += 1;
            }, 1000);
        },
        stopDurationTimer: function() {
            if(this.durationTimer) {
                window.clearInterval(this.durationTimer);
                this.durationTimer = null;
            }
        },
        startRingTimeoutTimer: function() {
            this.stopRingTimeoutTimer();
            this.updateRingSecondsRemaining();

            if(this.ringSecondsRemaining <= 0) {
                this.handleRingingTimeout();

                return;
            }

            this.ringTimeoutTimer = window.setInterval(() => {
                this.updateRingSecondsRemaining();

                if(this.ringSecondsRemaining <= 0) {
                    this.handleRingingTimeout();
                }
            }, 1000);
        },
        stopRingTimeoutTimer: function() {
            if(this.ringTimeoutTimer) {
                window.clearInterval(this.ringTimeoutTimer);
                this.ringTimeoutTimer = null;
            }
        },
        updateRingSecondsRemaining: function() {
            const expiresAt = Date.parse(this.call?.expires_at || '');

            if(Number.isFinite(expiresAt)) {
                this.ringSecondsRemaining = Math.max(0, Math.ceil((expiresAt - Date.now()) / 1000));

                return;
            }

            const startedAt = Date.parse(this.call?.timestamps?.started_at || '');

            if(Number.isFinite(startedAt)) {
                const elapsed = Math.max(0, Math.floor((Date.now() - startedAt) / 1000));
                this.ringSecondsRemaining = Math.max(0, defaultRingTimeoutSeconds - elapsed);

                return;
            }

            this.ringSecondsRemaining = defaultRingTimeoutSeconds;
        },
        handleRingingTimeout: function() {
            if(this.status !== 'ringing') {
                return false;
            }

            this.error = this.direction === 'outgoing' ? 'No answer.' : 'Missed call.';
            this.endCall('no_answer').catch(() => {
                this.finishCall('missed', 1600);
            });

            return true;
        },
        startConnectionTimeoutTimer: function() {
            if(this.connectionTimeoutTimer || this.status === 'connected') {
                return;
            }

            this.connectionTimeoutTimer = window.setTimeout(async () => {
                this.connectionTimeoutTimer = null;

                if(! ['accepted', 'connecting'].includes(this.status)) {
                    return;
                }

                this.error = 'Audio connection timed out.';
                await this.endCall('connection_timeout');
            }, connectionTimeoutSeconds * 1000);
        },
        stopConnectionTimeoutTimer: function() {
            if(this.connectionTimeoutTimer) {
                window.clearTimeout(this.connectionTimeoutTimer);
                this.connectionTimeoutTimer = null;
            }
        },
        hasLiveRemoteAudio: function() {
            return this.remoteAudioLive === true;
        },
        hasRemoteAudioPath: function() {
            return Boolean(this.remoteStream || this.nativeRemoteAudioConnected);
        },
        startRemoteAudioWatchdog: function() {
            if(this.remoteAudioWatchdogTimer || ! this.call?.call_uuid || this.status !== 'connected' || this.hasLiveRemoteAudio() || this.hasRemoteAudioPath() || this.remoteMuted || this.audioPlaybackBlocked) {
                return;
            }

            this.remoteAudioWatchdogTimer = window.setTimeout(async () => {
                this.remoteAudioWatchdogTimer = null;

                if(this.status !== 'connected' || this.hasLiveRemoteAudio() || this.hasRemoteAudioPath() || this.isFinal || this.remoteMuted || this.audioPlaybackBlocked) {
                    return;
                }

                try {
                    await this.peer?.refreshRemoteAudio?.();
                    await this.yieldToUiFrame();
                }
                catch(error) {}

                if(this.status !== 'connected' || this.hasLiveRemoteAudio() || this.hasRemoteAudioPath() || this.isFinal || this.remoteMuted || this.audioPlaybackBlocked) {
                    return;
                }

                await this.sendQualityReport({
                    network_quality: 'poor',
                    issue: 'remote_audio_missing',
                    connection_state: 'connected',
                    ice_connection_state: 'connected',
                    remote_audio_playing: false
                }).catch(() => {});
                this.error = 'Remote audio did not connect.';
                await this.endCall('connection_timeout');
            }, connectionTimeoutSeconds * 1000);
        },
        stopRemoteAudioWatchdog: function() {
            if(this.remoteAudioWatchdogTimer) {
                window.clearTimeout(this.remoteAudioWatchdogTimer);
                this.remoteAudioWatchdogTimer = null;
            }
        },
        syncRemoteAudioWatchdog: function() {
            if(this.status === 'connected' && ! this.hasLiveRemoteAudio() && ! this.hasRemoteAudioPath() && ! this.remoteMuted && ! this.audioPlaybackBlocked) {
                this.startRemoteAudioWatchdog();
            }
            else {
                this.stopRemoteAudioWatchdog();
            }
        },
        shouldWatchDegradedConnection: function() {
            return shouldWatchDegradedCallRecovery({
                status: this.status,
                networkState: this.networkState,
                hasLiveRemoteAudio: this.hasLiveRemoteAudio(),
                hasRemoteAudioPath: this.hasRemoteAudioPath(),
                remoteMuted: this.remoteMuted,
                audioPlaybackBlocked: this.audioPlaybackBlocked
            });
        },
        startDegradedConnectionTimeoutTimer: function() {
            if(this.degradedConnectionTimeoutTimer || ! this.call?.call_uuid || ! this.shouldWatchDegradedConnection()) {
                return;
            }

            this.degradedConnectionTimeoutTimer = window.setTimeout(async () => {
                this.degradedConnectionTimeoutTimer = null;

                if(! this.shouldWatchDegradedConnection() || this.isFinal) {
                    return;
                }

                if(this.hasLiveRemoteAudio()) {
                    this.syncDegradedConnectionTimeout();

                    return;
                }

                if(this.networkState === 'reconnecting') {
                    this.error = 'Audio connection was lost.';
                    await this.endCall('connection_lost');

                    return;
                }

                this.error = 'Remote audio was lost on a poor connection.';
                await this.endCall('connection_timeout');
            }, degradedConnectionTimeoutSeconds * 1000);
        },
        stopDegradedConnectionTimeoutTimer: function() {
            if(this.degradedConnectionTimeoutTimer) {
                window.clearTimeout(this.degradedConnectionTimeoutTimer);
                this.degradedConnectionTimeoutTimer = null;
            }
        },
        syncDegradedConnectionTimeout: function() {
            if(this.shouldWatchDegradedConnection()) {
                this.startDegradedConnectionTimeoutTimer();

                return;
            }

            this.stopDegradedConnectionTimeoutTimer();
        },
        startConnectingSyncTimer: function() {
            if(this.connectingSyncTimer || ! this.shouldSyncPendingCallState) {
                return;
            }

            this.connectingSyncTimer = window.setInterval(() => {
                this.reconcileActiveCall({
                    setupIfNeeded: true
                }).catch(() => {});
            }, connectingSyncIntervalMs);

            window.setTimeout(() => {
                if(
                    ! this.shouldSyncPendingCallState
                    || this.isFinal
                    || (this.isAnswering && this.direction === 'incoming')
                ) {
                    return;
                }

                this.reconcileActiveCall({
                    setupIfNeeded: true
                }).catch(() => {});
            }, initialConnectingSyncDelayMs);
        },
        stopConnectingSyncTimer: function() {
            if(this.connectingSyncTimer) {
                window.clearInterval(this.connectingSyncTimer);
                this.connectingSyncTimer = null;
            }
        },
        startReconnectTimeoutTimer: function() {
            if(this.reconnectTimeoutTimer || ! this.isActive) {
                return;
            }

            this.reconnectTimeoutTimer = window.setTimeout(async () => {
                this.reconnectTimeoutTimer = null;

                if(! this.isActive || this.networkState !== 'reconnecting') {
                    return;
                }

                if(! shouldForceReconnectHangup({
                    isActive: this.isActive,
                    networkState: this.networkState,
                    hasLiveRemoteAudio: this.hasLiveRemoteAudio(),
                    hasRemoteAudioPath: this.hasRemoteAudioPath(),
                    remoteMuted: this.remoteMuted,
                    audioPlaybackBlocked: this.audioPlaybackBlocked
                })) {
                    this.syncDegradedConnectionTimeout();

                    return;
                }

                this.error = 'Audio connection was lost.';
                await this.endCall('connection_lost');
            }, reconnectTimeoutSeconds * 1000);
        },
        stopReconnectTimeoutTimer: function() {
            if(this.reconnectTimeoutTimer) {
                window.clearTimeout(this.reconnectTimeoutTimer);
                this.reconnectTimeoutTimer = null;
            }
        },
        startHeartbeatTimer: function() {
            if(this.heartbeatTimer || ! this.call?.call_uuid || this.status !== 'connected') {
                return;
            }

            this.startHeartbeatEnvironmentListeners();
            this.heartbeatTimer = window.setInterval(() => {
                this.sendHeartbeat().catch(() => {});
            }, heartbeatIntervalMs);
            this.requestHeartbeatFlush('heartbeat_started', {
                immediate: true
            });
        },
        stopHeartbeatTimer: function() {
            if(this.heartbeatTimer) {
                window.clearInterval(this.heartbeatTimer);
                this.heartbeatTimer = null;
            }

            if(this.heartbeatFlushTimer) {
                window.clearTimeout(this.heartbeatFlushTimer);
                this.heartbeatFlushTimer = null;
            }

            this.stopHeartbeatEnvironmentListeners();
            this.heartbeatInFlight = false;
            this.pendingHeartbeatFlush = false;
        },
        quietRemoteOutputForRouteChange: function() {
            if(typeof window === 'undefined') {
                return;
            }

            this.audioRouteSettling = true;
            this.syncRemoteOutputVolume();

            if(this.audioRouteSettleTimer) {
                window.clearTimeout(this.audioRouteSettleTimer);
            }

            this.audioRouteSettleTimer = window.setTimeout(() => {
                this.audioRouteSettleTimer = null;
                this.audioRouteSettling = false;
                this.syncRemoteOutputVolume();
            }, speakerRouteSettleMs);
        },
        stopAudioRouteSettling: function() {
            if(this.audioRouteSettleTimer) {
                window.clearTimeout(this.audioRouteSettleTimer);
                this.audioRouteSettleTimer = null;
            }

            this.audioRouteSettling = false;
            this.syncRemoteOutputVolume();
        },
        setRemoteOutputVolume: function(volume) {
            const normalizedVolume = Number(volume);

            this.remoteOutputVolumeLevel = Math.max(0, Math.min(browserCallMaximumVolume, Number.isFinite(normalizedVolume) ? normalizedVolume : 1));

            try {
                this.peer?.setRemoteOutputVolume?.(this.remoteOutputVolumeLevel);
            }
            catch(error) {}
        },
        syncRemoteOutputVolume: function() {
            this.setRemoteOutputVolume(this.getTargetRemoteOutputVolume());
        },
        attachRemoteOutputElement: function(element) {
            try {
                this.peer?.attachRemoteOutputElement?.(element);
                this.syncRemoteOutputVolume();
            }
            catch(error) {}
        },
        unlockAudioFeedback: function() {
            this.ensureRingToneContext();
        },
        yieldToUiFrame: async function() {
            if(typeof window === 'undefined') {
                return;
            }

            await new Promise((resolve) => {
                window.requestAnimationFrame?.(() => {
                    window.setTimeout(resolve, uiFrameYieldDelayMs);
                }) || window.setTimeout(resolve, uiFrameYieldDelayMs);
            });
        },
        queueNativeBridgeTask: function(callback, delayMs = 0) {
            if(typeof window === 'undefined') {
                return false;
            }

            window.setTimeout(() => {
                try {
                    callback?.();
                }
                catch(error) {}
            }, Math.max(0, Number(delayMs || 0)));

            return true;
        },
        ensureRingToneContext: function() {
            if(typeof window === 'undefined') {
                return null;
            }

            const AudioContext = window.AudioContext || window.webkitAudioContext;

            if(! AudioContext) {
                return null;
            }

            if(! this.ringToneContext) {
                this.ringToneContext = markRaw(new AudioContext());
            }

            if(this.ringToneContext.state === 'suspended') {
                this.ringToneContext.resume().catch(() => {});
            }

            return this.ringToneContext;
        },
        startRingingFeedback: function() {
            if(this.ringToneTimer || this.status !== 'ringing') {
                return;
            }

            const playTone = () => {
                if(this.status !== 'ringing') {
                    this.stopRingingFeedback();

                    return;
                }

                this.direction === 'incoming' ? this.playIncomingRingTone() : this.playOutgoingRingTone();
            };
            const nativeBridgeHandled = this.startNativeRingtone(this.direction);

            if(! nativeBridgeHandled) {
                playTone();
            }

            this.ringToneTimer = window.setInterval(() => {
                if(! this.nativeRingtoneActive) {
                    playTone();
                }
            }, this.direction === 'incoming' ? incomingRingIntervalMs : outgoingRingIntervalMs);
        },
        stopRingingFeedback: function() {
            if(this.ringToneTimer) {
                window.clearInterval(this.ringToneTimer);
                this.ringToneTimer = null;
            }

            this.stopNativeRingtone();
            this.clearRingToneTimeouts();
            this.stopActiveRingToneNodes();

            if(typeof navigator !== 'undefined' && navigator.vibrate) {
                navigator.vibrate(0);
            }
        },
        playOutgoingRingTone: function() {
            this.playDualTone([440, 480], 1.05, 0.07, 'sine');
        },
        playIncomingRingTone: function() {
            this.queueRingTone(0, () => this.playDualTone([880, 660], 0.36, 0.15, 'triangle'));
            this.queueRingTone(520, () => this.playDualTone([980, 740], 0.36, 0.16, 'triangle'));
            this.queueRingTone(1100, () => this.playDualTone([880, 660], 0.42, 0.15, 'triangle'));

            if(typeof navigator !== 'undefined' && navigator.vibrate) {
                navigator.vibrate([420, 140, 420, 520]);
            }
        },
        queueRingTone: function(delayMs, callback) {
            if(! delayMs) {
                callback();

                return;
            }

            const timeout = window.setTimeout(() => {
                this.ringToneTimeouts = this.ringToneTimeouts.filter((item) => item !== timeout);

                if(this.status === 'ringing') {
                    callback();
                }
            }, delayMs);

            this.ringToneTimeouts.push(timeout);
        },
        clearRingToneTimeouts: function() {
            this.ringToneTimeouts.forEach((timeout) => window.clearTimeout(timeout));
            this.ringToneTimeouts = [];
        },
        stopActiveRingToneNodes: function() {
            this.ringToneNodes.forEach((node) => {
                try {
                    node.stop?.();
                }
                catch(error) {}

                try {
                    node.disconnect?.();
                }
                catch(error) {}
            });

            this.ringToneNodes = [];
        },
        playDualTone: function(frequencies, duration, volume, oscillatorType = 'sine') {
            return frequencies
                .map((frequency) => this.playTone(frequency, duration, volume / frequencies.length, oscillatorType))
                .some(Boolean);
        },
        playTone: function(frequency, duration, volume, oscillatorType = 'sine') {
            const context = this.ensureRingToneContext();

            if(! context) {
                return false;
            }

            try {
                const oscillator = context.createOscillator();
                const gain = context.createGain();
                const now = context.currentTime;

                oscillator.type = oscillatorType;
                oscillator.frequency.setValueAtTime(frequency, now);
                gain.gain.setValueAtTime(0.0001, now);
                gain.gain.exponentialRampToValueAtTime(volume, now + 0.02);
                gain.gain.exponentialRampToValueAtTime(0.0001, now + duration);

                oscillator.connect(gain);
                gain.connect(context.destination);
                this.ringToneNodes.push(oscillator, gain);
                oscillator.start(now);
                oscillator.stop(now + duration + 0.03);
                oscillator.onended = () => {
                    try {
                        oscillator.disconnect();
                        gain.disconnect();
                    }
                    catch(error) {}

                    this.ringToneNodes = this.ringToneNodes.filter((node) => node !== oscillator && node !== gain);
                };

                return true;
            }
            catch(error) {
                return false;
            }
        },
        getNativeCallBridge: function() {
            if(typeof window === 'undefined') {
                return null;
            }

            return window.ZulorsCallAudio || null;
        },
        enterNativeAudioMode: function() {
            const bridge = this.getNativeCallBridge();

            this.queueNativeBridgeTask(() => {
                bridge?.enterCall?.();
                bridge?.setSpeakerEnabled?.(this.speakerEnabled);
            });
        },
        exitNativeAudioMode: function() {
            const bridge = this.getNativeCallBridge();

            this.queueNativeBridgeTask(() => {
                bridge?.leaveCall?.();
            });
        },
        startNativeRingtone: function(direction) {
            const bridge = this.getNativeCallBridge();

            if(! bridge?.startRingtone) {
                this.nativeRingtoneActive = false;

                return false;
            }

            try {
                this.nativeRingtoneActive = Boolean(bridge.startRingtone(direction || 'incoming'));

                return this.nativeRingtoneActive;
            }
            catch(error) {
                this.nativeRingtoneActive = false;

                return false;
            }
        },
        stopNativeRingtone: function() {
            const bridge = this.getNativeCallBridge();

            this.nativeRingtoneActive = false;

            try {
                bridge?.stopRingtone?.();
            }
            catch(error) {}
        },
        setNativeSpeakerEnabled: function(isEnabled) {
            const bridge = this.getNativeCallBridge();

            this.queueNativeBridgeTask(() => {
                bridge?.setSpeakerEnabled?.(isEnabled);
            });
        },
        attachRealtimeChannel: function(chatId) {
            if(! chatId || ! window.ColibriBRD) {
                return false;
            }

            const channel = BRD.getChannel('CHAT', [chatId]);

            if(this.activeChannel === channel) {
                return true;
            }

            this.detachRealtimeChannel();
            this.activeChannel = channel;

            ColibriBRD.private(channel)
                .listen(BRD.getEvent('CALL_INCOMING'), this.handleIncoming)
                .listen(BRD.getEvent('CALL_ANSWERED'), this.handleAnswered)
                .listen(BRD.getEvent('CALL_DECLINED'), this.handleDeclined)
                .listen(BRD.getEvent('CALL_ENDED'), this.handleEnded)
                .listen(BRD.getEvent('CALL_BUSY'), this.handleBusy)
                .listen(BRD.getEvent('CALL_SIGNAL'), this.handleSignal);

            return true;
        },
        detachRealtimeChannel: function() {
            if(! this.activeChannel || ! window.ColibriBRD) {
                this.activeChannel = null;

                return false;
            }

            ColibriBRD.private(this.activeChannel)
                .stopListening(BRD.getEvent('CALL_INCOMING'))
                .stopListening(BRD.getEvent('CALL_ANSWERED'))
                .stopListening(BRD.getEvent('CALL_DECLINED'))
                .stopListening(BRD.getEvent('CALL_ENDED'))
                .stopListening(BRD.getEvent('CALL_BUSY'))
                .stopListening(BRD.getEvent('CALL_SIGNAL'));

            this.activeChannel = null;

            return true;
        },
        isCurrentCall: function(call = {}) {
            return Boolean(this.call?.call_uuid && call?.call_uuid === this.call.call_uuid);
        },
        sendBusyNotice: function() {
            const call = arguments[0] || {};
            const callUuid = call?.call_uuid;

            if(! callUuid || this.busyNoticeCallUuids.includes(callUuid)) {
                return false;
            }

            this.busyNoticeCallUuids.push(callUuid);

            Promise.resolve()
                .then(() => colibriAPI().messenger().sendTo(`calls/${callUuid}/busy`))
                .catch(() => {});

            return true;
        }
    }
});

export { createCallStore };
