import { ref, onBeforeUnmount } from 'vue';

const CAMERA_ERROR_MESSAGES = {
    NotAllowedError: 'Camera permission was denied. Allow camera access or choose a photo from your gallery.',
    PermissionDeniedError: 'Camera permission was denied. Allow camera access or choose a photo from your gallery.',
    NotFoundError: 'No camera was found on this device. Choose a photo from your gallery instead.',
    NotReadableError: 'The camera is already in use. Close other camera apps and try again.',
    SecurityError: 'Camera access requires a secure connection. Choose a photo from your gallery instead.',
};

function cameraErrorMessage(error) {
    return CAMERA_ERROR_MESSAGES[error?.name] || 'Camera could not be opened. Choose a photo from your gallery instead.';
}

export function useCameraCapture() {
    const phase = ref('closed');
    const previewUrl = ref('');
    const error = ref('');
    const facingMode = ref('environment');

    let stream = null;
    let capturedBlob = null;
    let startGeneration = 0;

    const revokePreview = () => {
        if (previewUrl.value && typeof URL !== 'undefined') URL.revokeObjectURL(previewUrl.value);
        previewUrl.value = '';
    };

    const stopStream = () => {
        stream?.getTracks?.().forEach(track => track.stop());
        stream = null;
    };

    const start = async videoElement => {
        const generation = ++startGeneration;
        stopStream();
        error.value = '';
        phase.value = 'requesting_permission';

        if (typeof navigator === 'undefined' || typeof window === 'undefined' || !navigator.mediaDevices?.getUserMedia || !window.isSecureContext) {
            error.value = 'Camera access is unavailable here. Choose a photo from your gallery instead.';
            phase.value = 'error';
            return false;
        }

        try {
            const nextStream = await navigator.mediaDevices.getUserMedia({
                video: {
                    facingMode: { ideal: facingMode.value },
                    width: { ideal: 1280 },
                    height: { ideal: 1280 },
                },
                audio: false,
            });
            if (generation !== startGeneration) {
                nextStream.getTracks?.().forEach(track => track.stop());
                return false;
            }
            stream = nextStream;
            if (!videoElement) {
                stopStream();
                phase.value = 'error';
                error.value = 'Camera preview is unavailable. Choose a photo from your gallery instead.';
                return false;
            }
            videoElement.srcObject = stream;
            await videoElement.play?.();
            if (generation !== startGeneration) return false;
            phase.value = 'live';
            return true;
        } catch (cameraError) {
            stopStream();
            error.value = cameraErrorMessage(cameraError);
            phase.value = 'error';
            return false;
        }
    };

    const open = () => {
        revokePreview();
        capturedBlob = null;
        error.value = '';
        phase.value = 'requesting_permission';
    };

    const capture = videoElement => new Promise(resolve => {
        if (phase.value !== 'live' || !videoElement?.videoWidth || !videoElement?.videoHeight) {
            error.value = 'The camera is not ready yet. Try again.';
            phase.value = 'error';
            resolve(false);
            return;
        }

        const canvas = document.createElement('canvas');
        canvas.width = videoElement.videoWidth;
        canvas.height = videoElement.videoHeight;
        const context = canvas.getContext('2d');
        if (!context) {
            error.value = 'The photo could not be captured. Try again.';
            phase.value = 'error';
            resolve(false);
            return;
        }
        context.drawImage(videoElement, 0, 0, canvas.width, canvas.height);
        canvas.toBlob(blob => {
            if (!blob) {
                error.value = 'The photo could not be captured. Try again.';
                phase.value = 'error';
                resolve(false);
                return;
            }
            revokePreview();
            capturedBlob = blob;
            previewUrl.value = URL.createObjectURL(blob);
            stopStream();
            phase.value = 'preview';
            resolve(true);
        }, 'image/jpeg', 0.92);
    });

    const retake = videoElement => {
        revokePreview();
        capturedBlob = null;
        return start(videoElement);
    };

    const switchCamera = videoElement => {
        facingMode.value = facingMode.value === 'environment' ? 'user' : 'environment';
        return start(videoElement);
    };

    const confirm = () => {
        if (!capturedBlob) return null;
        const file = new File([capturedBlob], `camera-${Date.now()}.jpg`, { type: 'image/jpeg' });
        revokePreview();
        capturedBlob = null;
        phase.value = 'closed';
        return file;
    };

    const close = () => {
        startGeneration += 1;
        stopStream();
        revokePreview();
        capturedBlob = null;
        error.value = '';
        phase.value = 'closed';
    };

    onBeforeUnmount(close);

    return { phase, previewUrl, error, facingMode, open, start, capture, retake, switchCamera, confirm, close };
}
