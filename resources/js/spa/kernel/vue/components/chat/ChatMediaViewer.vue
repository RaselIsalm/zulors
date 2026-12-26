<template>
    <Teleport to="body">
        <div v-if="viewerData" ref="dialog" class="chat-media-viewer" role="dialog" aria-modal="true" aria-label="Media preview">
            <header class="chat-media-viewer__header">
                <button ref="closeButton" type="button" class="chat-media-viewer__icon" aria-label="Close preview" v-on:click="close">×</button>
                <img v-if="viewerData.sender?.avatarUrl" v-bind:src="viewerData.sender.avatarUrl" alt="" class="chat-media-viewer__avatar">
                <div class="chat-media-viewer__identity">
                    <strong>{{ viewerData.sender?.name || 'Media' }}</strong>
                    <span v-if="viewerData.createdAt">{{ formattedDate }}</span>
                </div>
                <button v-if="viewerData.media.type === 'image' && !assetFailed" type="button" class="chat-media-viewer__icon"
                    v-bind:aria-label="zoomed ? 'Zoom out' : 'Zoom in'" v-on:click="zoomed = !zoomed">{{ zoomed ? '−' : '+' }}</button>
                <a
                    v-if="viewerData.canDownload"
                    class="chat-media-viewer__icon chat-media-viewer__download"
                    v-bind:href="viewerData.media.originalUrl || viewerData.media.sourceUrl"
                    download
                    target="_blank"
                    rel="noopener"
                    aria-label="Download media"
                >↓</a>
            </header>

            <main class="chat-media-viewer__content" v-on:click.self="close">
                <div v-if="assetFailed" class="chat-media-viewer__error" role="status">
                    <p>{{ $t('chat.playback_unavailable') }}</p>
                    <a v-if="viewerData.canDownload" :href="viewerData.media.originalUrl || viewerData.media.sourceUrl" target="_blank" rel="noopener" class="underline">{{ $t('chat.download_original') }}</a>
                    <button type="button" v-on:click="assetFailed = false">Retry preview</button>
                </div>
                <img
                    v-else-if="viewerData.media.type === 'image'"
                    v-bind:src="viewerData.media.sourceUrl"
                    alt="Media preview"
                    class="chat-media-viewer__image"
                    v-bind:class="{ 'chat-media-viewer__image--zoomed': zoomed }"
                    v-on:dblclick.stop="zoomed = !zoomed"
                    v-on:error="assetFailed = true"
                >
                <video
                    v-else
                    ref="videoPlayer"
                    v-bind:src="viewerData.media.sourceUrl"
                    v-bind:poster="viewerData.media.thumbnailUrl"
                    class="chat-media-viewer__video"
                    controls
                    playsinline
                    preload="metadata"
                    v-on:error="assetFailed = true"
                ></video>
            </main>

            <footer v-if="viewerData.canReply" class="chat-media-viewer__footer">
                <form class="chat-media-viewer__reply" v-on:submit.prevent="sendReply">
                    <input v-model.trim="replyText" type="text" placeholder="Reply…" aria-label="Reply to this media">
                    <button type="submit" v-bind:disabled="!replyText || sending">Send</button>
                </form>
            </footer>
        </div>
    </Teleport>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { colibriEventBus } from '@/kernel/events/bus/index.js';
import { createChatClientUid } from '@/kernel/helpers/chat/client-uid.js';
import { useChatMediaViewerStore } from '@/kernel/stores/chat-media-viewer.store.js';

const viewerStore = useChatMediaViewerStore();
const props = defineProps({ registerBack: Function });
const route = useRoute();
const history = useRouter().options.history;
const viewerData = computed(() => viewerStore.viewerData);
const replyText = ref('');
const sending = ref(false);
const zoomed = ref(false);
const assetFailed = ref(false);
const closeButton = ref(null);
const dialog = ref(null);
let previousOverflow;
let previousFocus;
let unregisterBack;
let unlistenHistory;
let viewerHistoryAdded = false;

const formattedDate = computed(() => {
    if(! viewerData.value?.createdAt) return '';
    const date = new Date(viewerData.value.createdAt);
    return Number.isNaN(date.getTime()) ? '' : date.toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' });
});

const close = (goBack = true) => {
    if(!viewerStore.viewerData) return;
    const shouldPop = goBack !== false && viewerHistoryAdded && history.state?.chatMediaViewer === true;
    viewerHistoryAdded = false;
    viewerStore.close();
    if(shouldPop) history.go(-1);
};

const sendReply = async () => {
    const content = replyText.value.trim();
    const target = viewerData.value;
    if (!content || Array.from(content).length > 2200 || sending.value || !target?.messageData) return;
    if (!colibriEventBus.all.get('messenger-message:quick-reply')?.length) {
        globalThis.toastError?.(__t('chat.open_conversation_to_reply')); return;
    }
    sending.value = true;
    try {
        await new Promise((resolve, reject) => colibriEventBus.emit('messenger-message:quick-reply', {
            chatId: target.chatId, messageData: target.messageData, content, clientUid: createChatClientUid(),
            onQueued: resolve, onError: reject,
        }));
        if (viewerData.value?.messageId === target.messageId && replyText.value.trim() === content) {
            replyText.value = '';
            close();
        }
    } catch (error) { globalThis.toastError?.(error.message); }
    finally { sending.value = false; }
};

const handleKeydown = (event) => {
    if(!viewerData.value) return;
    if(event.key === 'Escape') {
        event.preventDefault();
        close();
    }
    if(event.key !== 'Tab') return;
    const controls = [...(dialog.value?.querySelectorAll('button:not(:disabled), a[href], input, video[controls]') || [])];
    const first = controls[0];
    const last = controls.at(-1);
    if(event.shiftKey && document.activeElement === first) {
        event.preventDefault();
        last?.focus();
    } else if(!event.shiftKey && document.activeElement === last) {
        event.preventDefault();
        first?.focus();
    }
};

const restorePage = () => {
    if(previousOverflow === undefined) return;
    document.body.style.overflow = previousOverflow;
    previousOverflow = undefined;
    previousFocus?.focus({ preventScroll: true });
    previousFocus = null;
};

watch(viewerData, async (value) => {
    zoomed.value = false;
    assetFailed.value = false;
    replyText.value = '';
    if(value) {
        if(!viewerHistoryAdded && history.state && history.state.chatMediaViewer !== true) {
            history.push(route.fullPath, { chatMediaViewer: true });
            viewerHistoryAdded = true;
        }
        if(previousOverflow === undefined) {
            previousOverflow = document.body.style.overflow;
            previousFocus = document.activeElement;
        }
        document.body.style.overflow = 'hidden';
        await nextTick();
        closeButton.value?.focus();
    }
    else {
        restorePage();
    }
});

watch(() => route.fullPath, () => close(false));
watch(() => viewerData.value?.media?.sourceUrl, () => { assetFailed.value = false; });
const refreshMedia = (message) => {
    const current = viewerData.value;
    const media = message?.relations?.media;
    if (!current || current.chatId !== message.chat_uuid || current.messageId !== message.id || !media?.playback_url) return;
    // Update the open asset without resetting a reply being typed or adding history.
    current.media.sourceUrl = media.playback_url;
    current.media.originalUrl = media.source_url;
    current.messageData = message;
};
onMounted(() => {
    colibriEventBus.on('messenger-media:updated', refreshMedia);
    window.addEventListener('keydown', handleKeydown);
    unlistenHistory = history.listen(() => close(false));
    unregisterBack = props.registerBack?.(() => {
        if(!viewerData.value) return false;
        close();
        return true;
    });
});
onBeforeUnmount(() => {
    colibriEventBus.off('messenger-media:updated', refreshMedia);
    unregisterBack?.();
    unlistenHistory?.();
    window.removeEventListener('keydown', handleKeydown);
    restorePage();
    close(false);
});
</script>

<style scoped>
.chat-media-viewer { position: fixed; inset: 0; z-index: 1400; display: grid; grid-template-rows: auto minmax(0, 1fr) auto; background: var(--color-bg-pr, #fff); color: var(--color-lab-pr, #111827); }
.chat-media-viewer__header { min-height: 64px; display: flex; align-items: center; gap: 10px; padding: calc(8px + env(safe-area-inset-top, 0px)) 14px 8px; border-bottom: 1px solid var(--color-bord-pr, rgba(127,127,127,.18)); }
.chat-media-viewer__icon { display: grid; width: 42px; height: 42px; flex: 0 0 42px; place-items: center; border: 0; border-radius: 999px; background: transparent; color: inherit; font-size: 28px; cursor: pointer; text-decoration: none; }
.chat-media-viewer__icon:hover { background: var(--color-fill-qt, rgba(127,127,127,.12)); }
.chat-media-viewer__avatar { width: 36px; height: 36px; border-radius: 999px; object-fit: cover; }
.chat-media-viewer__identity { min-width: 0; display: flex; flex: 1; flex-direction: column; line-height: 1.2; }
.chat-media-viewer__identity strong { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 14px; }
.chat-media-viewer__identity span { margin-top: 3px; color: var(--color-lab-sc, #6b7280); font-size: 12px; }
.chat-media-viewer__download { margin-left: auto; font-size: 26px; }
.chat-media-viewer__content { min-height: 0; overflow: auto; display: flex; align-items: safe center; justify-content: safe center; padding: 12px; background: #050505; }
.chat-media-viewer__image,
.chat-media-viewer__video { display: block; max-width: 100%; max-height: 100%; object-fit: contain; border-radius: 18px; }
.chat-media-viewer__image { transition: transform .18s ease; cursor: zoom-in; transform-origin: center; }
.chat-media-viewer__image--zoomed { width: 145%; max-width: none; max-height: none; flex: none; cursor: zoom-out; }
.chat-media-viewer__error { color: white; text-align: center; }
.chat-media-viewer__error button { text-decoration: underline; cursor: pointer; min-height: 44px; }
.chat-media-viewer__footer { padding: 10px 14px calc(10px + env(safe-area-inset-bottom, 0px)); border-top: 1px solid var(--color-bord-pr, rgba(127,127,127,.18)); }
.chat-media-viewer__reply { display: flex; align-items: center; gap: 8px; max-width: 720px; margin: 0 auto; }
.chat-media-viewer__reply input { min-width: 0; flex: 1; height: 44px; border: 1px solid var(--color-bord-pr, rgba(127,127,127,.24)); border-radius: 999px; padding: 0 16px; background: var(--color-fill-qt, #f3f4f6); color: inherit; outline: none; }
.chat-media-viewer__reply input:focus { border-color: var(--color-brand-900, #4f46e5); }
.chat-media-viewer__reply button { height: 42px; padding: 0 16px; border: 0; border-radius: 999px; background: var(--color-brand-900, #4f46e5); color: white; font-weight: 700; }
.chat-media-viewer__reply button:disabled { opacity: .45; }
@media (min-width: 768px) {
    .chat-media-viewer__content { padding: 24px; }
    .chat-media-viewer__image,
    .chat-media-viewer__video { max-width: min(90vw, 1100px); }
    .chat-media-viewer__image--zoomed { max-width: none; }
}
</style>
