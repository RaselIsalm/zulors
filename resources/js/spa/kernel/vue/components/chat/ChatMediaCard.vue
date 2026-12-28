<template>
    <button
        type="button"
        class="chat-media-card"
        v-bind:class="[`chat-media-card--${variant}`, { 'chat-media-card--disabled': !canOpen }]"
        v-bind:style="frameStyle"
        v-bind:aria-label="ariaLabel"
        v-bind:aria-disabled="!canOpen"
        v-on:click.stop="handleTap"
    >
        <img
            v-if="mediaType === 'image' && displaySource"
            v-bind:src="displaySource"
            v-bind:alt="messageUser?.name || 'Photo'"
            class="chat-media-card__asset"
            loading="lazy"
            decoding="async"
            v-on:load="handleImageLoad"
            v-on:error="handleImageError"
        >
        <img
            v-else-if="mediaType === 'video' && posterSource && !imageFailed"
            v-bind:src="posterSource"
            alt=""
            aria-hidden="true"
            class="chat-media-card__asset"
            v-on:error="imageFailed = true"
        >
        <span v-else class="chat-media-card__placeholder" aria-hidden="true">{{ imageFailed ? $t('chat.preview_unavailable') : '' }}</span>

        <span v-if="mediaType === 'video' && canOpen" class="chat-media-card__play" aria-hidden="true">
            <span></span>
        </span>

        <span v-if="mediaType === 'video' && durationLabel" class="chat-media-card__duration">
            {{ durationLabel }}
        </span>

        <span v-if="pendingLabel" class="chat-media-card__status" aria-live="polite">
            <span class="chat-media-card__spinner" aria-hidden="true"></span>
            {{ pendingLabel }}
        </span>
    </button>
</template>

<script setup>
import { computed, ref, watch } from 'vue';
import { chatMediaDurationLabel, chatMediaFrameStyle } from '@/kernel/services/media/chat-media-presentation.js';
import { useChatMediaViewerStore } from '@/kernel/stores/chat-media-viewer.store.js';

const props = defineProps({
    messageData: { type: Object, required: true },
    variant: { type: String, default: 'mobile' },
    messageActionsOnTap: { type: Boolean, default: false },
});
const emit = defineEmits(['message-action']);

const viewerStore = useChatMediaViewerStore();
const detectedRatio = ref(null);
const imageFailed = ref(false);
const media = computed(() => props.messageData?.relations?.media || {});
const mediaType = computed(() => props.messageData?.type === 'video' ? 'video' : 'image');
const messageUser = computed(() => props.messageData?.relations?.user || {});
const imageSource = computed(() => media.value.thumbnail_url || media.value.poster_url || media.value.source_url || media.value.preview_url || '');
const useOriginal = ref(false);
const displaySource = computed(() => imageFailed.value ? '' : useOriginal.value ? (media.value.source_url || media.value.preview_url || '') : imageSource.value);
const handleImageError = () => {
    const original = media.value.source_url || media.value.preview_url;
    if (!useOriginal.value && original && original !== imageSource.value) useOriginal.value = true;
    else imageFailed.value = true;
};
const posterSource = computed(() => media.value.thumbnail_url || media.value.poster_url || '');
watch([imageSource, posterSource], () => { imageFailed.value = false; useOriginal.value = false; });
const frameStyle = computed(() => chatMediaFrameStyle(media.value, props.variant, detectedRatio.value));
const durationLabel = computed(() => chatMediaDurationLabel(media.value));
const isPending = computed(() => Boolean(props.messageData?.meta?.local_outgoing?.pending));
const progress = computed(() => Math.max(0, Math.min(100, Math.round(Number(props.messageData?.meta?.local_outgoing?.progress || media.value?.metadata?.upload_progress || 0)))));
const pendingLabel = computed(() => {
    if(!isPending.value) return !canOpen.value && media.value.status === 'processing' ? 'Preparing media' : '';
    if(['failed', 'expired', 'cancelled', 'auth_required'].includes(props.messageData?.meta?.local_outgoing?.stage)) return '';
    return progress.value ? `Sending ${progress.value}%` : 'Sending';
});
const viewerSource = computed(() => media.value.playback_url || media.value.source_url || media.value.preview_url || '');
const canOpen = computed(() => Boolean(viewerSource.value));
const ariaLabel = computed(() => mediaType.value === 'video'
    ? (canOpen.value ? 'Open video preview' : 'Video is being prepared')
    : (canOpen.value ? 'Open photo preview' : 'Photo is being prepared'));

const handleImageLoad = (event) => {
    const width = Number(event.target?.naturalWidth || 0);
    const height = Number(event.target?.naturalHeight || 0);
    if(width > 0 && height > 0 && !media.value.metadata?.dimensions && !media.value.metadata?.aspect_ratio) {
        detectedRatio.value = width / height;
    }
};

const openViewer = () => {
    if(! canOpen.value) return;

    viewerStore.open({
        chatId: props.messageData.chat_uuid,
        messageId: props.messageData.id,
        messageData: props.messageData,
        sender: {
            id: messageUser.value.id,
            name: messageUser.value.name,
            avatarUrl: messageUser.value.avatar_url,
        },
        createdAt: props.messageData?.date?.iso || '',
        media: {
            id: media.value.id,
            type: mediaType.value,
            sourceUrl: viewerSource.value,
            originalUrl: media.value.source_url || viewerSource.value,
            thumbnailUrl: posterSource.value,
            dimensions: media.value?.metadata?.dimensions || null,
            aspectRatio: media.value?.metadata?.aspect_ratio || detectedRatio.value,
            duration: media.value?.metadata?.duration_seconds || null,
        },
        canReply: !isPending.value && !props.messageData?.meta?.is_deleted,
        canDownload: !isPending.value && /^https?:\/\//i.test(viewerSource.value),
    });
};

const handleTap = () => {
    if(props.messageActionsOnTap) {
        emit('message-action');
        return;
    }

    openViewer();
};
</script>

<style scoped>
.chat-media-card {
    position: relative;
    display: block;
    overflow: hidden;
    padding: 0;
    border: 0;
    border-radius: 12px;
    background: #0f172a;
    color: white;
    cursor: pointer;
    isolation: isolate;
}
.chat-media-card--disabled { cursor: default; }
.chat-media-card__asset,
.chat-media-card__placeholder { position: absolute; inset: 0; width: 100%; height: 100%; }
.chat-media-card__asset { object-fit: cover; }
.chat-media-card__placeholder { background: linear-gradient(145deg, #1f2937, #0f172a); }
.chat-media-card__play {
    position: absolute; left: 50%; top: 50%; transform: translate(-50%, -50%);
    display: grid; width: 48px; height: 48px; place-items: center; border-radius: 999px;
    background: rgba(0, 0, 0, 0.48); backdrop-filter: blur(8px);
}
.chat-media-card__play span {
    width: 0; height: 0; margin-left: 3px;
    border-top: 8px solid transparent; border-bottom: 8px solid transparent; border-left: 13px solid white;
}
.chat-media-card__duration,
.chat-media-card__status {
    position: absolute; z-index: 2; border-radius: 999px; background: rgba(0, 0, 0, 0.66);
    color: white; font-size: 11px; font-weight: 600; line-height: 1; backdrop-filter: blur(8px);
}
.chat-media-card__duration { right: 8px; bottom: 8px; padding: 5px 7px; }
.chat-media-card__status { left: 8px; bottom: 8px; display: inline-flex; align-items: center; gap: 5px; padding: 6px 8px; }
.chat-media-card__spinner { width: 10px; height: 10px; border: 2px solid rgba(255,255,255,.35); border-top-color: white; border-radius: 50%; animation: chat-media-spin .8s linear infinite; }
@keyframes chat-media-spin { to { transform: rotate(360deg); } }
</style>

