<template>
    <CameraCapture :open="state.camera.open" @confirm="confirmCameraCapture" @cancel="closeCamera" @fallback="chooseFromGallery" />
    <PublicationSelection :items="selectedPublicationMedia" :disabled="state.isSubmitting" @remove="removePublicationMedia" />
	<div class="min-w-0 shrink-0 bg-bg-pr px-6" v-bind:class="[(isReplaying || state.videoRecorder.open || state.audioRecorder.open) ? 'border-t border-t-bord-card' : '']">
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

                    <textarea ref="messageInputField" rows="1" class="chat-composer-field min-w-0 flex-1 resize-none py-2 leading-normal text-lab-pr font-normal text-par-m bg-transparent outline-hidden placeholder:text-par-m placeholder:text-lab-sc placeholder:font-normal"
                        v-on:input="messageInputHandler"
                        v-on:compositionstart="messageInputHandler"
                        v-on:compositionupdate="messageInputHandler"
                        v-on:compositionend="messageInputHandler"
                        v-on:keydown.enter="submitForm"
                        v-bind:value="inputMessageText"
                    v-bind:placeholder="isReplaying ? $t('chat.write_reply') : $t('chat.write_message')"></textarea>

                    <div class="chat-composer-actions shrink-0 self-end py-1">
                        <div class="flex shrink-0 items-end gap-0.5">
                            <IconButton v-if="hasTyped" class="chat-composer-icon" aria-label="Send message" :disabled="state.isSubmitting" v-on:click="submitForm" iconName="send-03" iconType="solid"></IconButton>
                            <template v-else>
                                <IconButton class="chat-composer-icon" aria-label="Open camera" v-on:click.stop="openCamera" v-bind:disabled="state.isSubmitting" iconName="camera-01" iconType="line"></IconButton>
                                <IconButton class="chat-composer-icon" aria-label="Choose image" v-on:click.stop="triggerFileInput(messageImageFileInput)" v-bind:disabled="state.isSubmitting" iconName="image-01" iconType="line"></IconButton>
                                <div class="chat-composer-control relative">
                                    <IconButton class="chat-composer-icon" aria-label="More attachments" v-on:click.stop="toggleAttachments" iconName="plus-circle" iconType="line"></IconButton>
                                    <div v-if="state.attachments.open" v-outside-click="closeAttachments" class="popup-background-tr absolute bottom-8 right-0 z-50 w-56 overflow-hidden rounded-2xl border border-bord-pr py-1 shadow-2xl backdrop-blur-xl">
                                        <button type="button" v-on:click="triggerFileInput(messageVideoFileInput)" class="flex w-full items-center gap-3 px-4 py-3 text-left text-par-s font-medium text-lab-pr2 hover:bg-fill-qt">
                                            <SvgIcon type="line" name="video-recorder" classes="size-icon-small"></SvgIcon>
                                            <span class="truncate">Video</span>
                                        </button>
                                        <button type="button" v-on:click="triggerFileInput(messageDocumentFileInput)" class="flex w-full items-center gap-3 px-4 py-3 text-left text-par-s font-medium text-lab-pr2 hover:bg-fill-qt">
                                            <SvgIcon type="line" name="file-attachment-01" classes="size-icon-small"></SvgIcon>
                                            <span class="truncate">File</span>
                                        </button>
                                        <button type="button" v-on:click="sendLocation" class="flex w-full items-center gap-3 px-4 py-3 text-left text-par-s font-medium text-lab-pr2 hover:bg-fill-qt">
                                            <SvgIcon type="line" name="marker-pin-01" classes="size-icon-small"></SvgIcon>
                                            <span class="truncate">Location</span>
                                        </button>
                                    </div>
                                </div>
                                <IconButton class="chat-composer-icon" aria-label="Record voice message" v-on:click.stop="state.audioRecorder.open = true" iconName="microphone-01" iconType="line"></IconButton>
                            </template>
                        </div>
                    </div>
                </div>
            </div>
        </template>
	</div>

    <template v-if="state.videoRecorder.open">
        <VideoRecorder v-on:sendVideo="sendVideo" v-on:cancel="state.videoRecorder.open = false"></VideoRecorder>
    </template>

    <div class="hidden">
        <input v-on:change="sendImage" type="file" accept="image/jpeg,image/png,image/webp" ref="messageImageFileInput">
        <input v-on:change="sendVideoFile" type="file" accept="video/mp4, video/webm, video/quicktime" ref="messageVideoFileInput">
        <input v-on:change="sendDocument" type="file" accept=".pdf,.doc,.docx,.ppt,.pptx,.xls,.xlsx,.txt,.zip,.rar,application/pdf,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document,application/vnd.ms-powerpoint,application/vnd.openxmlformats-officedocument.presentationml.presentation,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/plain,application/zip,application/x-zip-compressed,application/x-rar-compressed,application/vnd.rar" ref="messageDocumentFileInput">
    </div>
</template>

<style scoped>
    .chat-composer-pill {
        padding: 0 0.5rem;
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
        flex: 0 0 2.75rem;
        min-width: 2.75rem;
        min-height: 2.75rem;
        width: 2.75rem;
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
	import { defineComponent, ref, computed, reactive, defineAsyncComponent, onMounted, onUnmounted, nextTick } from 'vue';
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
					colibriSounds.chatMessageSent();
				}
				catch(error) {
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
					if(repliedMessage.value) {
						payload.parent_id = repliedMessage.value.id;
						payload.parent_message = repliedMessage.value;
					}

					await chatStore.sendMessage(payload);
					repliedMessage.value = null;
					colibriSounds.chatMessageSent();
                }
            }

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
                if(event?.isComposing || event?.keyCode === 229) return;
                if (state.isSubmitting || mediaPublication.selecting.value) return;
                if (!event?.shiftKey && mediaPublication.selections.value.length) {
                    event?.preventDefault();
                    await mediaPublication.submit();
                    return;
                }
				if(! state.isSubmitting) {
					if (event?.shiftKey) {
						messageInputHandler();
					}
					else{
						event?.preventDefault();
						const submittedText = String(messageInputField.value?.value ?? inputMessageText.value).trim();
						inputMessageText.value = submittedText;
						if(! submittedText) {
							return;
						}
						const parentId = repliedMessage.value?.id || null;
						const clientUid = state.retry?.content === submittedText && state.retry?.parent_id === parentId
							? state.retry.client_uid
							: createChatClientUid();
						state.isSubmitting = true;
						inputMessageText.value = '';

						sendMessage({ content: submittedText, client_uid: clientUid })
							.then(() => { state.retry = null; })
							.catch((error) => {
								state.retry = { content: submittedText, parent_id: parentId, client_uid: clientUid };
								if(! inputMessageText.value) {
									inputMessageText.value = submittedText;
									resizeChatComposer(messageInputField.value);
								}
								const isQueued = chatStore.chatMessages.some((message) => message.meta?.local_outgoing?.client_uid === clientUid && message.meta?.local_outgoing?.stage === 'queued');
								if(isQueued) toastSuccess(__t('chat.queued_for_send'));
								else toastError(error?.message || error);
							})
							.finally(() => {
								state.isSubmitting = false;
							});

                        preserveInputFocus(messageInputField.value, '');
                        resizeChatComposer(messageInputField.value);
					}
				}
            }

            const sendVideo = async (videoData) => {
                state.videoRecorder.open = false;
                try {
                    if (await mediaPublication.select(videoData.blob, { expectedType: 'video', source: 'video-recorder' })) {
                        await mediaPublication.submit();
                        return;
                    }
                    throw new Error('Resumable R2 uploads are unavailable. The video was not sent to the application server.');
                } catch (error) { toastError(error.message); }
            }

            const sendAudio = async (audioData) => {
                state.audioRecorder.open = false;
                const extension = inferAudioExtension(audioData.mimeType || audioData.blob.type, 'webm');
                const mime = audioData.mimeType || audioData.blob.type || `audio/${extension}`;
                const file = new File([audioData.blob], `voice-note-${Date.now()}.${extension}`, { type: mime === 'video/webm' ? 'audio/webm' : mime });
                file.duration_seconds = audioData.duration;
                if (!await mediaPublication.select(file, { expectedType: 'audio', source: 'recorder' })) { toastError('Direct R2 audio uploads are unavailable. The recording was not sent to the application server.'); return; }
                await mediaPublication.submit();
                clearReplyAfterSend();
                colibriSounds.chatMessageSent();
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

            const sendImage = async (event) => {
                const file = event.target.files[0];
                resetFileInput(event);
                if (!file) return;
                try {
                    if (await mediaPublication.select(file, { expectedType: 'image', source: 'gallery' })) { resetFileInput(event); return; }
                } catch (error) { toastError(error.message); return; }

                if(file) toastError('Direct R2 photo uploads are unavailable. The file was not sent to the application server.');
                resetFileInput(event);
            }

            const sendVideoFile = async (event) => {
                const file = event.target.files[0];
                try {
                    if (await mediaPublication.select(file, { expectedType: 'video', source: 'video-picker' })) { resetFileInput(event); return; }
                    throw new Error('Resumable R2 uploads are unavailable. The video was not sent to the application server.');
                } catch (error) { if (file) toastError(error.message); }
                resetFileInput(event);
            }

            const sendDocument = async (event) => {
                const file = event.target.files[0];
                if(!file) return;
                try {
                    if (!await mediaPublication.select(file, { expectedType: 'document', source: 'document-picker' })) throw new Error('Direct R2 document uploads are unavailable. The file was not sent to the application server.');
                    await mediaPublication.submit();
                    clearReplyAfterSend();
                } catch(error) { toastError(error.message); }
                finally { resetFileInput(event); }
            }

            const closeAttachments = () => {
                state.attachments.open = false;
            }

            const triggerFileInput = (fileInput) => {
                closeAttachments();
                if (fileInput === messageImageFileInput.value || fileInput === messageVideoFileInput.value || fileInput === messageDocumentFileInput.value) {
                    const type = fileInput === messageImageFileInput.value
                        ? 'image'
                        : (fileInput === messageVideoFileInput.value ? 'video' : 'document');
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

                state.isSubmitting = true;

                navigator.geolocation.getCurrentPosition(async (position) => {
                    const latitude = position.coords.latitude;
                    const longitude = position.coords.longitude;

                    try {
						await sendMessage({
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
