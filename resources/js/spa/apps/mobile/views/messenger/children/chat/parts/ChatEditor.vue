<template>
	<ToastNotification></ToastNotification>
    <CameraCapture :open="state.camera.open" @confirm="confirmCameraCapture" @cancel="closeCamera" @fallback="chooseFromGallery" />
    <PublicationSelection :items="selectedPublicationMedia" :disabled="state.isSubmitting" @remove="removePublicationMedia" />

    <template v-if="state.videoRecorder.open">
        <VideoRecordPreview></VideoRecordPreview>
    </template>
    <template v-else-if="state.audioRecorder.open">
        <AudioRecorder v-on:sendAudio="sendAudio" v-on:cancel="state.audioRecorder.open = false"></AudioRecorder>
    </template>
    <template v-else>
        <template v-if="repliedMessage">
            <MessageReplyPreview v-bind:messageData="repliedMessage" v-on:cancel="cancelReply" v-bind:key="repliedMessage.id"></MessageReplyPreview>
        </template>

        <div class="chat-composer-shell">
            <div class="chat-composer-pill">
                <div class="chat-composer-control shrink-0 self-end">
                    <PrimaryIconButton class="chat-composer-icon" aria-label="Open camera" v-on:click.stop="openCamera" v-bind:disabled="state.isSubmitting" iconName="camera-01" iconType="line" iconSize="icon-normal"></PrimaryIconButton>
                </div>

                <div class="min-w-0 flex-1">
                    <textarea ref="messageContentField" rows="1" class="chat-composer-field"
                        v-on:input="messageInputHandler"
                        v-on:compositionstart="messageInputHandler"
                        v-on:compositionupdate="messageInputHandler"
                        v-on:compositionend="messageInputHandler"
                        v-bind:value="messageContent"
                    v-bind:placeholder="inputPlaceholder"></textarea>
                </div>

                <div class="chat-composer-actions shrink-0 self-end">
                    <div class="inline-flex shrink-0 items-end gap-0.5">
                        <PrimaryIconButton v-if="hasTyped" class="chat-composer-icon" aria-label="Send message" :disabled="state.isSubmitting" v-on:click="submitForm" iconName="send-03" iconSize="icon-normal" buttonColor="text-brand-900"></PrimaryIconButton>
                        <template v-else>
                            <PrimaryIconButton class="chat-composer-icon" aria-label="Record voice message" iconName="microphone-01" iconType="line" iconSize="icon-normal" v-bind:disabled="state.isSubmitting" v-on:click.stop="state.audioRecorder.open = true"></PrimaryIconButton>
                            <PrimaryIconButton class="chat-composer-icon" aria-label="Choose image" iconName="image-01" iconType="line" iconSize="icon-normal" v-bind:disabled="state.isSubmitting" v-on:click.stop="triggerFileInput(messageImageFileInput)"></PrimaryIconButton>
                            <div class="chat-composer-control relative shrink-0">
                                <PrimaryIconButton class="chat-composer-icon" aria-label="Choose emoji" iconName="face-smile" iconType="line" iconSize="icon-normal" v-bind:disabled="state.isSubmitting" v-on:click.stop="toggleQuickEmoji"></PrimaryIconButton>
                                <ChatQuickEmojiPicker
                                    :open="state.quickEmoji.open"
                                    placement="right"
                                    @select="sendQuickEmoji"
                                    @close="closeQuickEmoji"
                                ></ChatQuickEmojiPicker>
                            </div>
                            <div class="chat-composer-control relative shrink-0">
                                <PrimaryIconButton class="chat-composer-icon" aria-label="More attachments" iconName="plus-circle" iconType="line" iconSize="icon-normal" v-bind:disabled="state.isSubmitting" v-on:click.stop="toggleAttachments"></PrimaryIconButton>
                                <div v-if="state.attachments.open" v-outside-click="closeAttachments" class="popup-background-tr absolute bottom-full right-0 z-[70] mb-2 w-56 overflow-hidden rounded-2xl border border-bord-pr py-1 shadow-2xl backdrop-blur-xl">
                                    <button type="button" v-on:click="triggerFileInput(messageVideoFileInput)" class="flex w-full items-center gap-3 px-4 py-3 text-left text-par-s font-semibold text-lab-pr2 hover:bg-fill-qt">
                                        <span class="size-icon-small shrink-0"><SvgIcon type="line" name="video-recorder" classes="size-full"></SvgIcon></span>
                                        <span class="truncate">Video</span>
                                    </button>
                                    <button type="button" v-on:click="triggerFileInput(messageDocumentFileInput)" class="flex w-full items-center gap-3 px-4 py-3 text-left text-par-s font-semibold text-lab-pr2 hover:bg-fill-qt">
                                        <span class="size-icon-small shrink-0"><SvgIcon type="line" name="file-attachment-01" classes="size-full"></SvgIcon></span>
                                        <span class="truncate">File</span>
                                    </button>
                                    <button type="button" v-on:click="sendLocation" class="flex w-full items-center gap-3 px-4 py-3 text-left text-par-s font-semibold text-lab-pr2 hover:bg-fill-qt">
                                        <span class="size-icon-small shrink-0"><SvgIcon type="line" name="marker-pin-01" classes="size-full"></SvgIcon></span>
                                        <span class="truncate">Location</span>
                                    </button>
                                </div>
                            </div>
                        </template>
                    </div>
                </div>
            </div>
        </div>

        <div class="hidden">
            <input v-on:change="sendImage" type="file" accept="image/jpeg,image/png,image/webp" ref="messageImageFileInput">
            <input v-on:change="sendVideoFile" type="file" accept="video/mp4, video/webm, video/quicktime" ref="messageVideoFileInput">
            <input v-on:change="sendDocument" type="file" accept=".pdf,.doc,.docx,.ppt,.pptx,.xls,.xlsx,.txt,.zip,.rar,application/pdf,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document,application/vnd.ms-powerpoint,application/vnd.openxmlformats-officedocument.presentationml.presentation,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/plain,application/zip,application/x-zip-compressed,application/x-rar-compressed,application/vnd.rar" ref="messageDocumentFileInput">
        </div>
    </template>

    <template v-if="state.videoRecorder.open">
        <VideoRecorder v-on:sendVideo="sendVideo" v-on:cancel="state.videoRecorder.open = false"></VideoRecorder>
    </template>
</template>

<style scoped>
    .chat-composer-shell {
        position: relative;
        z-index: 20;
        min-width: 0;
        padding: 0.5rem max(0.75rem, var(--mobile-safe-right, env(safe-area-inset-right, 0px))) 0 max(0.75rem, var(--mobile-safe-left, env(safe-area-inset-left, 0px)));
        background: var(--color-bg-pr, #fff);
    }

    .chat-composer-pill {
        display: flex;
        align-items: flex-end;
        min-width: 0;
        min-height: 3.375rem;
        gap: 0.125rem;
        padding: 0.25rem;
        border: 1px solid var(--color-bord-pr, rgba(127, 127, 127, 0.18));
        border-radius: 1.75rem;
        background: var(--color-bg-pr, #fff);
        box-shadow: 0 1px 2px rgba(18, 28, 45, 0.04);
        transition: border-color 160ms ease, box-shadow 160ms ease, background-color 160ms ease;
    }

    .chat-composer-pill:focus-within {
        border-color: var(--color-brand-900, currentColor);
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

    .chat-composer-icon :deep(svg) {
        flex: 0 0 auto;
    }

    .chat-composer-field {
        display: block;
        width: 100%;
        min-width: 0;
        height: 40px;
        min-height: 40px;
        max-height: 132px;
        resize: none;
        border: 0;
        border-radius: 0;
        background: transparent;
        color: var(--color-lab-pr, #111827);
        font-size: max(16px, var(--text-par-m, 0.9375rem));
        line-height: 1.4;
        padding: 0.5rem;
        overflow-x: hidden;
        overflow-y: hidden;
        overflow-wrap: anywhere;
        word-break: break-word;
        outline: none;
        box-sizing: border-box;
        -webkit-appearance: none;
        appearance: none;
        scrollbar-width: thin;
    }

    .chat-composer-field::placeholder {
        color: var(--color-lab-sc, #6b7280);
        white-space: nowrap;
        font-size: var(--text-par-m, 0.9375rem);
    }
</style>

<script>
	import { defineAsyncComponent, defineComponent, ref, reactive, computed, nextTick, onMounted, onUnmounted } from 'vue';
	import { useChatStore } from '@M/store/chats/chat.store.js';
    import { useChatMediaPublication } from '@/kernel/vue/composables/media-publication/index.js';
    import PublicationSelection from '@/kernel/vue/components/media/publications/PublicationSelection.vue';
    import ChatQuickEmojiPicker from '@/kernel/vue/components/chat/ChatQuickEmojiPicker.vue';
	import { useInputHandlers } from '@/kernel/vue/composables/input/index.js';
	import { colibriSounds } from '@/kernel/services/sounds/index.js';
	import { createChatClientUid } from '@/kernel/helpers/chat/client-uid.js';
	import { colibriEventBus } from '@/kernel/events/bus/index.js';
    import { inferAudioExtension } from '@/kernel/helpers/media/audio/index.js';
    import { resizeChatComposer, useChatComposerSizing } from '@/kernel/vue/composables/chat-composer/index.js';

	import PrimaryIconButton from '@M/components/inter-ui/buttons/PrimaryIconButton.vue';
	import ToastNotification from '@M/components/notifications/toast/ToastNotification.vue';
	import MessageReplyPreview from '@M/views/messenger/children/chat/parts/editor/MessageReplyPreview.vue';
    import VideoRecorder from '@M/views/messenger/children/chat/parts/form/VideoRecorder.vue';
    import AudioRecorder from '@M/views/messenger/children/chat/parts/form/AudioRecorder.vue';
    import VideoRecordPreview from '@M/views/messenger/children/chat/parts/form/VideoRecordPreview.vue';

	export default defineComponent({
		emits: ['typing'],
		setup: function (props, context) {
			const chatStore = useChatStore();
			const messageContentField = ref(null);
            useChatComposerSizing(messageContentField);
            const messageImageFileInput = ref(null);
            const messageVideoFileInput = ref(null);
            const messageDocumentFileInput = ref(null);
			const messageContent = ref('');
			const repliedMessage = ref(null);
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

			const handleReplyEvent = (event) => {
				repliedMessage.value = event.messageData;

				if(messageContentField.value) {
					messageContentField.value.focus();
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
					if(String(event.chatId) === String(chatStore.chatId) && !messageContent.value) {
						messageContent.value = content;
						resizeChatComposer(messageContentField.value);
						repliedMessage.value = parentMessage;
						state.retry = { content, parent_id: parentMessage.id, client_uid: clientUid };
					}
					const isQueued = chatStore.chatMessages.some((message) => message.meta?.local_outgoing?.client_uid === clientUid && message.meta?.local_outgoing?.stage === 'queued');
					if(isQueued) toastSuccess(__t('chat.queued_for_send'));
					else toastError(error?.message || error);
				}
			};

			onMounted(() => {
				resizeChatComposer(messageContentField.value);
				colibriEventBus.on('messenger-message:reply', handleReplyEvent);
				colibriEventBus.on('messenger-message:quick-reply', handleQuickReplyEvent);
			});

			onUnmounted(() => {
				colibriEventBus.off('messenger-message:reply', handleReplyEvent);
				colibriEventBus.off('messenger-message:quick-reply', handleQuickReplyEvent);
			});

			const messageInputHandler = function(event) {
				if(event?.target) {
					messageContent.value = event.target.value;
				}

				resizeChatComposer(messageContentField.value);

				context.emit('typing');
			}

            const mediaPublication = useChatMediaPublication(chatStore, messageContent, repliedMessage, state);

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

                const parentMessage = repliedMessage.value;
                const payload = {
                    content: emoji,
                    client_uid: createChatClientUid(),
                    parent_message: parentMessage || null,
                };

                if (parentMessage) payload.parent_id = parentMessage.id;

                state.isSubmitting = true;
                try {
                    await chatStore.sendMessage(payload);
                    repliedMessage.value = null;
                    colibriSounds.chatMessageSent();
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
                if (state.isSubmitting || mediaPublication.selecting.value) return;
                if (!event?.shiftKey && mediaPublication.selections.value.length) {
                    event?.preventDefault();
                    await mediaPublication.submit();
                    return;
                }
            const content = String(messageContentField.value?.value ?? messageContent.value).trim();
            messageContent.value = content;

            if(! content) {
                return;
            }

            const payload = {
                content: content,
                parent_message: repliedMessage.value || null,
            };

            if(repliedMessage.value) {
                payload.parent_id = repliedMessage.value.id;
            }

			const parentId = payload.parent_id || null;
			payload.client_uid = state.retry?.content === content && state.retry?.parent_id === parentId
				? state.retry.client_uid
				: createChatClientUid();

            state.isSubmitting = true;
            messageContent.value = '';

            preserveInputFocus(messageContentField.value, '');
            resizeChatComposer(messageContentField.value);
            colibriSounds.chatMessageSent();
			chatStore.sendMessage(payload).then(() => {
				state.retry = null;
				repliedMessage.value = null;
			}).catch((error) => {
				state.retry = { content, parent_id: parentId, client_uid: payload.client_uid };
				if(! messageContent.value) {
					messageContent.value = content;
					resizeChatComposer(messageContentField.value);
				}
				if(payload.parent_message) {
					repliedMessage.value = payload.parent_message;
				}
				const isQueued = chatStore.chatMessages.some((message) => message.meta?.local_outgoing?.client_uid === payload.client_uid && message.meta?.local_outgoing?.stage === 'queued');
				if(isQueued) toastSuccess(__t('chat.queued_for_send'));
				else toastError(error);
            }).finally(() => {
                state.isSubmitting = false;
            });
            }

            const getFileExtension = (file) => {
                return file.name.split('.').pop().toLowerCase();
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

            const resetFileInput = (event) => {
                event.target.value = '';
            }

            const getReplyId = () => {
                return repliedMessage.value ? repliedMessage.value.id : null;
            }

            const clearReplyAfterSend = () => {
                repliedMessage.value = null;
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

            const closeAttachments = () => {
                state.attachments.open = false;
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
                        await chatStore.sendMessage({
                            content: `https://www.google.com/maps?q=${latitude},${longitude}`,
                            message_type: 'location',
                            parent_id: getReplyId(),
                        });

                        clearReplyAfterSend();
                        colibriSounds.chatMessageSent();
                    }
                    catch(error) {
                        toastError(error);
                    }
                    finally {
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

			return {
                selectedPublicationMedia: mediaPublication.selections,
                removePublicationMedia: mediaPublication.remove,
				state: state,
				messageContent: messageContent,
				submitForm: submitForm,
				repliedMessage: repliedMessage,
                messageContentField: messageContentField,
                messageImageFileInput: messageImageFileInput,
                messageVideoFileInput: messageVideoFileInput,
                messageDocumentFileInput: messageDocumentFileInput,
				messageInputHandler: messageInputHandler,
                sendVideo: sendVideo,
                sendAudio: sendAudio,
				isReplaying: computed(() => {
					return repliedMessage.value !== null;
				}),
                hasTyped: computed(() => {
					return messageContent.value.trim().length > 0 || mediaPublication.selections.value.length > 0;
                }),
                sendImage: sendImage,
                sendVideoFile: sendVideoFile,
                sendDocument: sendDocument,
                sendLocation: sendLocation,
                triggerFileInput: triggerFileInput,
                closeAttachments: closeAttachments,
                openCamera: openCamera,
                closeCamera: closeCamera,
                chooseFromGallery: chooseFromGallery,
                confirmCameraCapture: confirmCameraCapture,
                closeQuickEmoji: closeQuickEmoji,
                toggleQuickEmoji: toggleQuickEmoji,
                sendQuickEmoji: sendQuickEmoji,
                toggleAttachments: toggleAttachments,
				cancelReply: () => {
					repliedMessage.value = null;
				},
				inputPlaceholder: computed(() => {
					if(state.isSubmitting) {
						return __t('chat.sending_message');
					}

					else if(repliedMessage.value) {
						return __t('chat.write_reply');
					}

					return __t('chat.write_message');
				})
			};
		},
		components: {
            PublicationSelection,
            ChatQuickEmojiPicker,
			PrimaryIconButton: PrimaryIconButton,
			ToastNotification: ToastNotification,
			MessageReplyPreview: MessageReplyPreview,
            VideoRecorder: VideoRecorder,
            VideoRecordPreview: VideoRecordPreview,
            AudioRecorder: AudioRecorder,
            CameraCapture: defineAsyncComponent(() => import('@/kernel/vue/components/media/camera/CameraCapture.vue')),
		}
	});
</script>
