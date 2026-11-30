<template>
    <Teleport to="body">
        <div v-if="open" class="fixed inset-0 z-[1100] flex items-center justify-center bg-black/80 p-4" role="dialog" aria-modal="true" aria-label="Camera" @click.self="cancel">
            <div class="camera-capture-shell relative flex max-h-full w-full max-w-xl flex-col overflow-hidden rounded-3xl bg-black text-white shadow-2xl">
                <div class="flex items-center justify-between px-4 py-3">
                    <strong class="text-par-l">Camera</strong>
                    <button type="button" class="inline-flex size-10 items-center justify-center rounded-full bg-white/10" aria-label="Close camera" @click="cancel">×</button>
                </div>

                <div class="relative flex min-h-0 flex-1 items-center justify-center bg-black">
                    <video v-if="phase !== 'preview'" ref="videoElement" autoplay playsinline muted class="max-h-[70vh] w-full object-contain" :class="{ hidden: phase === 'error' }"></video>
                    <img v-else-if="phase === 'preview'" :src="previewUrl" alt="Captured photo preview" class="max-h-[70vh] w-full object-contain">
                    <div v-else-if="phase === 'error'" class="flex min-h-64 flex-col items-center justify-center gap-4 px-6 text-center">
                        <p class="text-par-s text-white/85">{{ error }}</p>
                        <button type="button" class="rounded-full bg-white px-5 py-2 text-par-s font-semibold text-black" @click="chooseFromGallery">Choose from gallery</button>
                    </div>
                    <div v-else class="min-h-64"></div>
                </div>

                <div class="flex items-center justify-center gap-4 px-4 py-4">
                    <template v-if="phase === 'live'">
                        <button type="button" class="inline-flex size-16 items-center justify-center rounded-full border-4 border-white bg-white/20" aria-label="Take photo" @click="takePhoto">
                            <span class="size-12 rounded-full bg-white"></span>
                        </button>
                        <button type="button" class="absolute right-4 inline-flex size-10 items-center justify-center rounded-full bg-white/10" aria-label="Switch camera" @click="switchCamera">
                            <span aria-hidden="true">↻</span>
                        </button>
                    </template>
                    <template v-else-if="phase === 'preview'">
                        <button type="button" class="rounded-full bg-white/15 px-5 py-2.5 text-par-s font-semibold" @click="retakePhoto">Retake</button>
                        <button type="button" class="rounded-full bg-brand-900 px-6 py-2.5 text-par-s font-semibold" @click="usePhoto">✓ Use photo</button>
                    </template>
                    <button v-else-if="phase === 'error'" type="button" class="rounded-full bg-white/15 px-5 py-2.5 text-par-s font-semibold" @click="tryAgain">Try again</button>
                </div>
            </div>
        </div>
    </Teleport>
</template>

<script setup>
import { nextTick, ref, watch } from 'vue';
import { useCameraCapture } from '@/kernel/vue/composables/media/camera-capture.js';

const props = defineProps({ open: { type: Boolean, default: false } });
const emit = defineEmits(['confirm', 'cancel', 'fallback']);
const videoElement = ref(null);
const { phase, previewUrl, error, open: openCamera, start, capture, retake, switchCamera: changeCamera, confirm, close } = useCameraCapture();

watch(() => props.open, async isOpen => {
    if (!isOpen) {
        close();
        return;
    }
    openCamera();
    await nextTick();
    await start(videoElement.value);
});

const cancel = () => {
    close();
    emit('cancel');
};

const takePhoto = () => capture(videoElement.value);
const retakePhoto = async () => {
    await nextTick();
    await retake(videoElement.value);
};
const switchCamera = async () => {
    await nextTick();
    await changeCamera(videoElement.value);
};
const tryAgain = async () => {
    await nextTick();
    await start(videoElement.value);
};
const chooseFromGallery = () => {
    close();
    emit('fallback');
};
const usePhoto = () => {
    const file = confirm();
    if (!file) return;
    emit('confirm', file);
};
</script>

<style scoped>
.camera-capture-shell { min-height: min(92vh, 760px); }
</style>
