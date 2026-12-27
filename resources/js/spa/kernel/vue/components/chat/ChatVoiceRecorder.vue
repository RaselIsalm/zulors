<template>
    <div class="flex min-h-16 flex-wrap items-center justify-between gap-2 border-t border-bord-pr px-3 py-2" @keydown.esc.stop.prevent="cancel">
        <p v-if="phase === 'requesting'" role="status">{{ $t('chat.voice_requesting') }}</p>
        <div v-else-if="phase === 'recording'" class="flex items-center gap-2">
            <span class="size-2 rounded-full bg-red-700" aria-hidden="true"></span>
            <span>{{ $t('chat.voice_recording') }} {{ $filters.formatTime(elapsed) }}</span>
        </div>
        <p v-else-if="phase === 'finalizing'" role="status">{{ $t('chat.voice_preparing') }}</p>
        <audio v-if="previewUrl" class="h-11 w-64 min-w-0 max-w-full" :src="previewUrl"
            :aria-label="$t('chat.voice_playback')" controls preload="metadata"></audio>
        <div class="ml-auto flex gap-2">
            <button ref="cancelButton" class="min-h-11 rounded-lg px-3 text-lab-pr focus-visible:ring-2" type="button" :disabled="phase === 'sending'" @click="cancel">{{ $t('chat.voice_cancel') }}</button>
            <button v-if="phase === 'recording'" class="min-h-11 rounded-lg bg-brand-900 px-3 text-white focus-visible:ring-2" type="button" @click="stop">{{ $t('chat.voice_stop') }}</button>
            <button v-if="previewUrl" class="min-h-11 rounded-lg bg-brand-900 px-3 text-white focus-visible:ring-2 disabled:opacity-60" type="button" :disabled="phase !== 'preview'" @click="send">{{ $t(phase === 'sending' ? 'chat.voice_sending' : 'chat.voice_send') }}</button>
        </div>
        <p v-if="sendError" class="basis-full break-words text-sm text-red-700" role="alert">{{ sendError }}</p>
    </div>
</template>

<script setup>
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { colibriEventBus } from '@/kernel/events/bus/index.js';
import { useAudioRecorder } from '@/kernel/vue/composables/record/audio-recorder.js';

const props = defineProps({ sendRecording: { type: Function, required: true } });
const emit = defineEmits(['cancel', 'sent', 'error']);
const phase = ref('requesting');
const previewUrl = ref('');
const sendError = ref('');
const cancelButton = ref(null);
const maxDuration = 120;
const recorder = useAudioRecorder({ maxDuration });
const { elapsed, isRecording, errorMessage } = recorder;
let recording = null;
let active = true;

onMounted(async () => {
    cancelButton.value?.focus({ preventScroll: true });
    try {
        const result = await recorder.startMic();
        if (!active) return;
        if (!result.ok || !recorder.startRecording()) throw new Error(errorMessage.value);
        phase.value = 'recording';
        colibriEventBus.emit('media:pause-all');
    } catch (error) {
        if (active) emit('error', error.message || __t('chat.voice_unavailable'));
    }
});

async function stop() {
    if (phase.value !== 'recording') return;
    phase.value = 'finalizing';
    try {
        recording = await recorder.finalizeRecording();
        if (!active) return;
        if (!recording?.blob?.size) throw new Error(errorMessage.value || __t('chat.voice_empty'));
        recording.clientUid = crypto.randomUUID();
        previewUrl.value = URL.createObjectURL(recording.blob);
        phase.value = 'preview';
    } catch (error) {
        if (active) emit('error', error.message || __t('chat.voice_unavailable'));
    } finally {
        recorder.stopMic();
    }
}

watch(isRecording, value => {
    if (!value && phase.value === 'recording') stop();
});

async function send() {
    if (phase.value !== 'preview') return;
    sendError.value = '';
    phase.value = 'sending';
    try {
        await props.sendRecording(recording);
        if (active) emit('sent');
    } catch (error) {
        if (!active) return;
        sendError.value = error.message || __t('chat.voice_unavailable');
        phase.value = 'preview';
    }
}

function cancel() {
    if (phase.value !== 'sending') emit('cancel');
}

onBeforeUnmount(() => {
    active = false;
    if (previewUrl.value) URL.revokeObjectURL(previewUrl.value);
});
</script>
