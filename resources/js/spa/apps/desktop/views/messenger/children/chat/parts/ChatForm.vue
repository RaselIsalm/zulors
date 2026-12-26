<template>
    <CameraCapture :open="state.camera.open" @confirm="confirmCameraCapture" @cancel="closeCamera" @fallback="chooseFromGallery" />
    <div v-if="selectingAttachments" class="px-4 py-2 text-xs text-lab-sc" role="status">{{ $t('chat.preparing_attachments') }}</div>
    <PublicationSelection :items="selectedPublicationMedia" :disabled="state.isSubmitting" @remove="removePublicationMedia" />
	<div class="min-w-0 shrink-0 bg-bg-pr px-2 sm:px-6" v-bind:class="[(isReplaying || state.videoRecorder.open || state.audioRecorder.open) ? 'border-t border-t-bord-card' : '']">
        <template v-if="state.videoRecorder.open">
            <VideoRecordPreview></VideoRecordPreview>
        </template>
        <template v-else-if="state.audioRecorder.open">
            <AudioRecorder v-on:cancel="state.audioRecorder.open = false" v-on:sendAudio="sendAudio"></AudioRecorder>
        </template>
        <template v-else>
            <div class="min-w-0 py-4">
                <div v-if="isReplaying" class="mb-3">
                    <MessageReplyPreview v-on:cancel="cancelMessageReply" v-bind:key="repliedMessage.id" v-bind:messageData="repliedMessage"></MessageReplyPreview>
                </div>
                <div class="chat-composer-pill relative flex min-w-0 items-end gap-1 border border-bord-pr bg-fill-qt rounded-3xl leading-none">
                    <div class="chat-composer-control shrink-0 self-end py-1">
                        <div class="relative">
                            <IconButton class="chat-composer-icon" aria-label="Choose emoji" v-on:click.stop="toggleQuickEmoji" v-bind:disabled="state.isSubmitting" iconName="face-smile" iconType="line"></IconButton>
                            <ChatQuickEmojiPicker
                                :open="state.quickEmoji.open"
                                placement="left"
                                @select="sendQuickEmoji"
                                @close="closeQuickEmoji"
                            ></ChatQuickEmojiPicker>
                        </div>
                    </div>

                    <textarea @paste="pasteAttachments" @drop="dropAttachments" @dragover.prevent @keydown.esc="closeAttachments(); closeQuickEmoji()" ref="messageInputField" rows="1" aria-label="Message" :aria-invalid="messageLength > 2200" class="chat-composer-field min-w-0 flex-1 resize-none py-2 leading-normal text-lab-pr font-normal text-par-m bg-transparent outline-hidden placeholder:text-par-m placeholder:text-lab-sc placeholder:font-normal"
                        v-on:input="messageInputHandler"
                        v-on:compositionstart="messageInputHandler"
                        v-on:compositionupdate="messageInputHandler"
                        v-on:compositionend="messageInputHandler"
                        v-on:keydown.enter="submitForm"
                        v-bind:value="inputMessageText"
                    v-bind:placeholder="isReplaying ? $t('chat.write_reply') : $t('chat.write_message')"></textarea>

                    <div class="chat-composer-actions shrink-0 self-end py-1">
                        <div class="flex shrink-0 items-end gap-0.5">
                            <IconButton v-if="hasTyped" class="chat-composer-icon" aria-label="Send message" :disabled="state.isSubmitting || selectingAttachments" v-on:click="submitForm" iconName="send-03" iconType="solid"></IconButton>
                            <template v-if="true">
                                <IconButton class="chat-composer-icon chat-composer-secondary" aria-label="Open camera" v-on:click.stop="openCamera" v-bind:disabled="state.isSubmitting" iconName="camera-01" iconType="line"></IconButton>
                                <IconButton class="chat-composer-icon chat-composer-secondary" aria-label="Choose image" v-on:click.stop="triggerFileInput(messageImageFileInput)" v-bind:disabled="state.isSubmitting" iconName="image-01" iconType="line"></IconButton>
                                <div class="chat-composer-control relative">
                                    <IconButton class="chat-composer-icon" aria-label="More attachments" v-on:click.stop="toggleAttachments" iconName="plus-circle" iconType="line"></IconButton>
                                    <div v-if="state.attachments.open" v-outside-click="closeAttachments" class="popup-background-tr absolute bottom-8 right-0 z-50 w-56 overflow-hidden rounded-2xl border border-bord-pr py-1 shadow-2xl backdrop-blur-xl">
                                        <button type="button" @click="openCamera" class="flex w-full px-4 py-3 text-left text-par-s text-lab-pr2">{{ $t('chat.open_camera') }}</button>
                                        <button type="button" @click="triggerFileInput(messageImageFileInput)" class="flex w-full px-4 py-3 text-left text-par-s text-lab-pr2">{{ $t('chat.choose_image') }}</button>
                                        <button type="button" @click="state.audioRecorder.open = true; closeAttachments()" class="flex w-full px-4 py-3 text-left text-par-s text-lab-pr2">{{ $t('chat.record_voice') }}</button>
                                        <button type="button" @click="triggerFileInput(messageAudioFileInput)" class="flex w-full px-4 py-3 text-left text-par-s text-lab-pr2">{{ $t('chat.choose_audio') }}</button>
                                        <button type="button" @click="state.videoRecorder.open = true; closeAttachments()" class="flex w-full px-4 py-3 text-left text-par-s text-lab-pr2">{{ $t('chat.record_video') }}</button>
                                        <button type="button" v-on:click="triggerFileInput(messageVideoFileInput)" class="flex w-full items-center gap-3 px-4 py-3 text-left text-par-s font-medium text-lab-pr2 hover:bg-fill-qt">
                                            <SvgIcon type="line" name="video-recorder" classes="size-icon-small"></SvgIcon>
                                            <span class="truncate">{{ $t('chat.attachment_video') }}</span>
                                        </button>
                                        <button type="button" v-on:click="triggerFileInput(messageDocumentFileInput)" class="flex w-full items-center gap-3 px-4 py-3 text-left text-par-s font-medium text-lab-pr2 hover:bg-fill-qt">
                                            <SvgIcon type="line" name="file-attachment-01" classes="size-icon-small"></SvgIcon>
                                            <span class="truncate">{{ $t('chat.attachment_file') }}</span>
                                        </button>
                                        <button type="button" v-on:click="sendLocation" class="flex w-full items-center gap-3 px-4 py-3 text-left text-par-s font-medium text-lab-pr2 hover:bg-fill-qt">
                                            <SvgIcon type="line" name="marker-pin-01" classes="size-icon-small"></SvgIcon>
                                            <span class="truncate">{{ $t('chat.attachment_location') }}</span>
                                        </button>
                                    </div>
                                </div>
                                <IconButton class="chat-composer-icon chat-composer-secondary" aria-label="Record voice message" v-on:click.stop="state.audioRecorder.open = true" iconName="microphone-01" iconType="line"></IconButton>
                            </template>
                        </div>
                    </div>
                </div>
                <div v-if="messageLength > 2000" class="px-3 pt-1 text-xs text-lab-sc" role="status">{{ messageLength }}/2200</div>
            </div>
        </template>
	</div>

    <template v-if="state.videoRecorder.open">
        <VideoRecorder v-on:sendVideo="sendVideo" v-on:cancel="state.videoRecorder.open = false"></VideoRecorder>
    </template>

    <div class="hidden">
        <input @change="sendAudioFile" type="file" multiple accept="audio/mpeg,audio/mp4,audio/aac,audio/ogg,audio/webm,audio/wav,.m4a" ref="messageAudioFileInput">
        <input v-on:change="sendImage" type="file" multiple accept="image/jpeg,image/png,image/webp" ref="messageImageFileInput">
        <input v-on:change="sendVideoFile" type="file" multiple accept="video/mp4, video/webm, video/quicktime" ref="messageVideoFileInput">
        <input v-on:change="sendDocument" type="file" multiple accept=".pdf,.doc,.docx,.ppt,.pptx,.xls,.xlsx,.txt,.zip,.rar,application/pdf,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document,application/vnd.ms-powerpoint,application/vnd.openxmlformats-officedocument.presentationml.presentation,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/plain,application/zip,application/x-zip-compressed,application/x-rar-compressed,application/vnd.rar" ref="messageDocumentFileInput">
    </div>
</template>

<style scoped>
    @media (max-width: 639px) {
        .chat-composer-pill :deep(.chat-composer-secondary) { display: none; }
    }

    .chat-composer-pill {
        padding: 0 0.25rem;
        box-shadow: 0 1px 2px rgba(18, 28, 45, 0.04);
        transition: border-color 160ms ease, box-shadow 160ms ease, background-color 160ms ease;
    }

    .chat-composer-pill:focus-within {
        border-color: var(--color-brand-900);
        box-shadow: 0 0 0 3px color-mix(in srgb, var(--color-brand-900, #465fff) 10%, transparent), 0 2px 8px rgba(18, 28, 45, 0.06);
    }

    .chat-composer-control,
    .chat-composer-actions {
        display: flex;
        flex: 0 0 auto;
        align-items: flex-end;
    }

    .chat-composer-pill :deep(.chat-composer-icon) {
        flex: 0 0 2.5rem;
        min-width: 2.5rem;
        min-height: 2.75rem;
        width: 2.5rem;
        height: 2.75rem;
        touch-action: manipulation;
    }

    .chat-composer-field::placeholder {
        white-space: nowrap;
    }

	.chat-composer-field {
		box-sizing: border-box;
		min-width: 0;
		min-height: 40px;
		height: 40px;
		max-height: 132px;
		padding-inline: 0.5rem;
		font-size: max(16px, 1rem);
		line-height: 1.4;
		overflow-x: hidden;
		overflow-y: hidden;
		overflow-wrap: anywhere;
		word-break: break-word;
		display: block;
		border: 0;
		scrollbar-width: thin;
	}

	.chat-composer-icon :deep(svg) {
		width: var(--spacing-icon-normal, 22px);
		height: var(--spacing-icon-normal, 22px);
	}
</style>

<script>
import { useConversationDraft } from '@/kernel/vue/composables/chat/use-conversation-draft.js';
	import { defineComponent, ref, computed, watch, reactive, defineAsyncComponent, onMounted, onUnmounted, nextTick } from 'vue';
	import { useInputHandlers } from '@/kernel/vue/composables/input/index.js';
    import { inferAudioExtension } from '@/kernel/helpers/media/audio/index.js';
	import { useChatStore } from '@D/store/chats/chat.store.js';
    import { useChatMediaPublication } from '@/kernel/vue/composables/media-publication/index.js';
    import PublicationSelection from '@/kernel/vue/components/media/publications/PublicationSelection.vue';
    import ChatQuickEmojiPicker from '@/kernel/vue/components/chat/ChatQuickEmojiPicker.vue';
	import { colibriEventBus } from '@/kernel/events/bus/index.js';
	import { colibriSounds } from '@/kernel/services/sounds/index.js';
	import { createChatClientUid } from '@/kernel/helpers/chat/client-uid.js';
	import { resizeChatComposer, useChatComposerSizing } from '@/kernel/vue/composables/chat-composer/index.js';

	import MessageReplyPreview from '@D/views/messenger/children/chat/parts/form/MessageReplyPreview.vue';
    import IconButton from '@D/views/messenger/children/chat/parts/ui/IconButton.vue';
    import VideoRecorder from '@D/views/messenger/children/chat/parts/form/VideoRecorder.vue';
    import AudioRecorder from '@D/views/messenger/children/chat/parts/form/AudioRecorder.vue';
    import VideoRecordPreview from '@D/views/messenger/children/chat/parts/form/VideoRecordPreview.vue';

	export default defineComponent({
		emits: ['typing'],
		setup: function (props, context) {
			const repliedMessage = ref(null);
			const chatStore = useChatStore();
			const messageInputField = ref(null);
            useChatComposerSizing(messageInputField);
            const messageImageFileInput = ref(null);
            const messageVideoFileInput = ref(null);
            const messageDocumentFileInput = ref(null);
            const messageAudioFileInput = ref(null);
			const inputMessageText = ref('');
			const { preserveInputFocus } = useInputHandlers();
			const state = reactive({
				isSubmitting: false,
                videoRecorder: {
                    open: false,
                },
                audioRecorder: {
                    open: false,
                },
                camera: {
                    open: false,
                },
                quickEmoji: {
                    open: false,
                },
                attachments: {
                    open: false,
                },
				retry: null,
			});

            const messageInputHandler = function(event) {
                if(event?.target) {
                    inputMessageText.value = event.target.value;
                }

                resizeChatComposer(messageInputField.value);

				context.emit('typing');
            }

			const handleReplyEvent = (event) => {
                if (event.messageData?.chat_uuid && event.messageData.chat_uuid !== chatStore.chatId) return;
				repliedMessage.value = event.messageData;

				if(messageInputField.value) {
					messageInputField.value.focus();
				}
			};

			const handleQuickReplyEvent = async (event = {}) => {
				const content = String(event.content || '').trim();
				const parentMessage = event.messageData;
				const clientUid = event.clientUid || createChatClientUid();

				if(! content || !parentMessage?.id || String(event.chatId) !== String(chatStore.chatId)) return;

				try {
					const sending = chatStore.sendMessage({
						content,
						parent_id: parentMessage.id,
						parent_message: parentMessage,
						client_uid: clientUid,
					});
					nextTick(() => colibriEventBus.emit('messenger-message:scroll-to-reply', event.chatId));
					await sending;
                    event.onQueued?.();

				}
				catch(error) {
                    if (event.onError) { event.onError(error); return; }
					if(String(event.chatId) === String(chatStore.chatId) && !inputMessageText.value) {
						inputMessageText.value = content;
						resizeChatComposer(messageInputField.value);
						repliedMessage.value = parentMessage;
						state.retry = { content, parent_id: parentMessage.id, client_uid: clientUid };
					}
					const isQueued = chatStore.chatMessages.some((message) => message.meta?.local_outgoing?.client_uid === clientUid && message.meta?.local_outgoing?.stage === 'queued');
					if(isQueued) toastSuccess(__t('chat.queued_for_send'));
					else toastError(error?.message || error);
				}
			};

			onMounted(() => {
				resizeChatComposer(messageInputField.value);
				colibriEventBus.on('messenger-message:reply', handleReplyEvent);
				colibriEventBus.on('messenger-message:quick-reply', handleQuickReplyEvent);
			});

			onUnmounted(() => {
				colibriEventBus.off('messenger-message:reply', handleReplyEvent);
				colibriEventBus.off('messenger-message:quick-reply', handleQuickReplyEvent);
			});

            const sendMessage = async function(payload = null) {
                if(payload !== null) {
                    const targetChat = chatStore.chatId;
                    const targetActor = chatStore.cacheViewerId;
                    const targetReply = repliedMessage.value;
					if(repliedMessage.value) {
						payload.parent_id = repliedMessage.value.id;
						payload.parent_message = repliedMessage.value;
					}

					await chatStore.sendMessage({ ...payload, chat_id: targetChat });
                    if (chatStore.chatId === targetChat && chatStore.cacheViewerId === targetActor && repliedMessage.value === targetReply) repliedMessage.value = null;

                }
            }

            watch(() => chatStore.chatId, () => {
                state.audioRecorder.open = false; state.videoRecorder.open = false; state.camera.open = false;
                state.attachments.open = false; state.quickEmoji.open = false;
            });
            const conversationDraft = useConversationDraft(chatStore, inputMessageText, repliedMessage, messageInputField);
            const mediaPublication = useChatMediaPublication(chatStore, inputMessageText, repliedMessage, state);

            const closeQuickEmoji = () => {
                state.quickEmoji.open = false;
            };

            const toggleQuickEmoji = () => {
                closeAttachments();
                state.quickEmoji.open = !state.quickEmoji.open;
            };

            const toggleAttachments = () => {
                closeQuickEmoji();
                state.attachments.open = !state.attachments.open;
            };

            const sendQuickEmoji = async (emoji) => {
                closeQuickEmoji();
                if (state.isSubmitting || !emoji) return;

                state.isSubmitting = true;
                try {
                    await sendMessage({
                        content: emoji,
                        client_uid: createChatClientUid(),
                    });
                } catch (error) {
                    toastError(error?.message || error);
                } finally {
                    state.isSubmitting = false;
                }
            };

            const openCamera = () => {
                closeQuickEmoji();
                closeAttachments();
                state.camera.open = true;
            };

            const closeCamera = () => {
                state.camera.open = false;
            };

            const chooseFromGallery = () => {
                closeCamera();
                mediaPublication.pick('image', messageImageFileInput.value).catch(error => toastError(error.message));
            };

            const confirmCameraCapture = async file => {
                closeCamera();
                try {
                    if (!await mediaPublication.select(file, { expectedType: 'image', source: 'camera' })) throw new Error('Camera photos are unavailable right now.');
                    await mediaPublication.submit();
                } catch (error) { toastError(error.message); }
            };

            const submitForm = async function(event) {
                if (event?.isComposing || event?.keyCode === 229 || event?.shiftKey || state.isSubmitting || mediaPublication.selecting.value) return;
                event?.preventDefault();
                if (mediaPublication.selections.value.length) { await mediaPublication.submit(); return; }
                state.isSubmitting = true;
                try { await conversationDraft.submit();
                } catch (error) { toastError(error?.message || error); }
                finally { state.isSubmitting = false; }
            };

            const sendVideo = async (videoData) => {
                state.videoRecorder.open = false;
                try {
                    if (await mediaPublication.select(videoData.blob, { expectedType: 'video', source: 'video-recorder' })) {
                        await mediaPublication.submit();
                        return;
                    }
                    throw new Error(__t('chat.attachment_unavailable'));
                } catch (error) { toastError(error.message); }
            }

            const sendAudio = async (audioData) => {
                try {
                const extension = inferAudioExtension(audioData.mimeType || audioData.blob.type, 'webm');
                const mime = audioData.mimeType || audioData.blob.type || `audio/${extension}`;
                const file = new File([audioData.blob], `voice-note-${Date.now()}.${extension}`, { type: mime === 'video/webm' ? 'audio/webm' : mime });
                file.duration_seconds = audioData.duration;
                const alreadySelected = mediaPublication.selections.value.some(item => item.recording_blob === audioData.blob);
                if (!alreadySelected && !await mediaPublication.select(file, { expectedType: 'audio', source: 'recorder' })) { toastError(__t('chat.attachment_unavailable')); return; }
                const selection = mediaPublication.selections.value.at(-1);
                if (!alreadySelected && selection) selection.recording_blob = audioData.blob;
                if (await mediaPublication.submit()) state.audioRecorder.open = false;


                } catch (error) { toastError(error?.message || error); }
            }

            const getFileExtension = (file) => {
                return file.name.split('.').pop().toLowerCase();
            }

            const resetFileInput = (event) => {
                event.target.value = '';
            }

            const getReplyId = () => {
                return repliedMessage.value ? repliedMessage.value.id : null;
            }

            const clearReplyAfterSend = () => {
                repliedMessage.value = null;
            }

            const getVideoDuration = (file) => {
                return new Promise((resolve) => {
                    const video = document.createElement('video');
                    const objectUrl = URL.createObjectURL(file);

                    video.preload = 'metadata';
                    video.onloadedmetadata = function() {
                        URL.revokeObjectURL(objectUrl);
                        resolve(Math.max(1, Math.ceil(video.duration || 1)));
                    };

                    video.onerror = function() {
                        URL.revokeObjectURL(objectUrl);
                        resolve(1);
                    };

                    video.src = objectUrl;
                });
            }

            const selectFiles = async (files, type = null) => {
                const list = Array.from(files || []);
                if (list.length + mediaPublication.selections.value.length > 10) { toastError(__t('chat.attachment_limit')); return; }
                const chatId = chatStore.chatId;
                for (const file of list) {
                    if (chatStore.chatId !== chatId) break;
                    try {
                        if (!await mediaPublication.select(file, { expectedType: type })) throw new Error(__t('chat.attachment_unavailable'));
                    } catch (error) { toastError(error.message); }
                }
            };
            const fileSelection = type => async event => {
                const files = Array.from(event.target.files || []);
                event.target.value = '';
                await selectFiles(files, type);
            };
            const sendImage = fileSelection('image');
            const sendVideoFile = fileSelection('video');
            const sendDocument = fileSelection('document');
            const sendAudioFile = fileSelection('audio');
            const pasteAttachments = event => {
                const files = event.clipboardData?.files;
                if (files?.length) { event.preventDefault(); selectFiles(files); }
            };
            const dropAttachments = event => {
                if (event.dataTransfer?.files?.length) { event.preventDefault(); selectFiles(event.dataTransfer.files); }
            };

            const closeAttachments = () => {
                state.attachments.open = false;
            }

            const triggerFileInput = (fileInput) => {
                closeAttachments();
                if (fileInput === messageImageFileInput.value || fileInput === messageVideoFileInput.value || fileInput === messageDocumentFileInput.value || fileInput === messageAudioFileInput.value) {
                    const type = fileInput === messageImageFileInput.value
                        ? 'image'
                        : (fileInput === messageVideoFileInput.value ? 'video' : fileInput === messageAudioFileInput.value ? 'audio' : 'document');
                    mediaPublication.pick(type, fileInput).catch(error => toastError(error.message));
                    return;
                }

                nextTick(() => {
                    fileInput?.click();
                });
            }

            const sendLocation = async () => {
                closeAttachments();

                if(! navigator.geolocation) {
                    toastError('Location is not supported by this browser.');

                    return false;
                }

                const locationChat = chatStore.chatId;
                const locationActor = chatStore.cacheViewerId;
                const locationReply = repliedMessage.value;
                state.isSubmitting = true;

                navigator.geolocation.getCurrentPosition(async (position) => {
                    if (chatStore.cacheViewerId !== locationActor) { state.isSubmitting = false; return; }
                    const latitude = position.coords.latitude;
                    const longitude = position.coords.longitude;

                    try {
						await chatStore.sendMessage({
                            chat_id: locationChat, parent_id: locationReply?.id || null,
                            content: `https://www.google.com/maps?q=${latitude},${longitude}`,
                            message_type: 'location',
                        });
                    }
                    catch(error) {
                        toastError(error);
					} finally {
						state.isSubmitting = false;
                    }
                }, (error) => {
                    state.isSubmitting = false;
                    toastError(error.message);
                }, {
                    enableHighAccuracy: true,
                    timeout: 10000,
                    maximumAge: 60000,
                });
            }

			return {
                messageLength: computed(() => Array.from(inputMessageText.value).length),
                selectingAttachments: mediaPublication.selecting,
                messageAudioFileInput, sendAudioFile, pasteAttachments, dropAttachments,
                selectedPublicationMedia: mediaPublication.selections,
                removePublicationMedia: mediaPublication.remove,
				state: state,
				repliedMessage: repliedMessage,
				messageInputHandler: messageInputHandler,
				submitForm: submitForm,
                sendVideo: sendVideo,
                sendAudio: sendAudio,
                messageInputField: messageInputField,
                messageImageFileInput: messageImageFileInput,
                messageVideoFileInput: messageVideoFileInput,
                messageDocumentFileInput: messageDocumentFileInput,
                inputMessageText: inputMessageText,
				hasTyped: computed(() => {
					return inputMessageText.value.trim().length > 0 || mediaPublication.selections.value.length > 0;
				}),
				isReplaying: computed(() => {
					return (repliedMessage.value !== null);
				}),
				cancelMessageReply: () => {
					repliedMessage.value = null;
                },
                sendImage: sendImage,
                sendVideoFile: sendVideoFile,
                sendDocument: sendDocument,
                sendLocation: sendLocation,
                closeAttachments: closeAttachments,
                triggerFileInput: triggerFileInput,
				openCamera: openCamera,
				closeCamera: closeCamera,
				chooseFromGallery: chooseFromGallery,
				confirmCameraCapture: confirmCameraCapture,
                closeQuickEmoji: closeQuickEmoji,
                toggleQuickEmoji: toggleQuickEmoji,
                sendQuickEmoji: sendQuickEmoji,
                toggleAttachments: toggleAttachments,
			};
		},
		components: {
            PublicationSelection,
            CameraCapture: defineAsyncComponent(() => import('@/kernel/vue/components/media/camera/CameraCapture.vue')),
            ChatQuickEmojiPicker,
            IconButton: IconButton,
			MessageReplyPreview: MessageReplyPreview,
            VideoRecorder: VideoRecorder,
            VideoRecordPreview: VideoRecordPreview,
            AudioRecorder: AudioRecorder,
		}
	});
</script>
