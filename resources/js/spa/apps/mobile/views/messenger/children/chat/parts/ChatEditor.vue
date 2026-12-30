<template>
	<ToastNotification></ToastNotification>
    <CameraCapture :open="state.camera.open" @confirm="confirmCameraCapture" @cancel="closeCamera" @fallback="chooseFromGallery" />
    <div v-if="selectingAttachments" class="px-4 py-2 text-xs text-lab-sc" role="status">{{ $t('chat.preparing_attachments') }}</div>
    <PublicationSelection :items="selectedPublicationMedia" :disabled="state.isSubmitting || state.audioRecorder.open" @remove="removePublicationMedia" />

    <div class="chat-composer-shell">
        <AudioRecorder v-if="state.audioRecorder.open" :send-recording="sendVoiceRecording"
            @cancel="closeVoiceRecorder" @sent="closeVoiceRecorder" @error="voiceRecorderError" />
        <template v-else>
            <MessageReplyPreview v-if="repliedMessage" :messageData="repliedMessage" @cancel="cancelReply" :key="repliedMessage.id" />
            <div class="chat-composer-pill" @keydown.esc="closeAttachments(); closeQuickEmoji()">
                <textarea @paste="pasteAttachments" @drop="dropAttachments" @dragover.prevent ref="messageContentField" rows="1" aria-label="Message" :aria-invalid="messageLength > 2200" class="chat-composer-field"
                        v-on:input="messageInputHandler"
                        v-on:compositionstart="messageInputHandler"
                        v-on:compositionupdate="messageInputHandler"
                        v-on:compositionend="messageInputHandler"
                        v-bind:value="messageContent"
                    v-bind:placeholder="inputPlaceholder"></textarea>
                <div class="chat-composer-actions">
                    <div class="relative">
                        <PrimaryIconButton class="chat-composer-icon" aria-label="Choose emoji" :aria-expanded="state.quickEmoji.open" :disabled="state.isSubmitting"
                            iconName="face-smile" iconType="line" @click.stop="toggleQuickEmoji" v-longpress:500="openQuickEmoji" />
                        <ChatQuickEmojiPicker :open="state.quickEmoji.open" placement="right" @select="sendQuickEmoji" @close="closeQuickEmoji" />
                    </div>
                    <PrimaryIconButton class="chat-composer-icon" ref="voiceTrigger" :aria-label="$t('chat.record_voice')"
                        :disabled="state.isSubmitting || selectingAttachments" iconName="microphone-01" iconType="line" @click.stop="openVoiceRecorder" />
                    <div class="relative">
                        <PrimaryIconButton class="chat-composer-icon" ref="attachmentTrigger" :aria-label="$t('chat.attachment_actions')"
                            :aria-expanded="state.attachments.open" :disabled="state.isSubmitting" iconName="plus-circle" iconType="line" @click.stop="toggleAttachments" />
                        <ChatAttachmentMenu v-if="state.attachments.open" @select="chooseAttachment" @close="closeAttachmentMenu" />
                    </div>
                </div>
                <PrimaryIconButton v-if="hasTyped" class="chat-composer-icon chat-composer-send" aria-label="Send message"
                    :disabled="state.isSubmitting || selectingAttachments" iconName="send-03" iconType="solid"
                    @pointerdown="preserveSendFocus" @click="submitForm" />
            </div>
            <div v-if="messageLength > 2000" class="px-3 text-xs text-lab-sc" role="status">{{ messageLength }}/2200</div>
        </template>
    </div>

    <div class="hidden">
        <input @change="sendAudioFile" type="file" multiple accept="audio/mpeg,audio/mp4,audio/aac,audio/ogg,audio/webm,audio/wav,.m4a" ref="messageAudioFileInput">
        <input v-on:change="sendImage" type="file" multiple accept="image/jpeg,image/png,image/webp" ref="messageImageFileInput">
        <input v-on:change="sendVideoFile" type="file" multiple accept="video/*,.mp4,.m4v,.mov,.webm,.avi,.mpg,.mpeg,.3gp,.3g2,.mkv" ref="messageVideoFileInput">
        <input v-on:change="sendDocument" type="file" multiple accept=".pdf,.doc,.docx,.ppt,.pptx,.xls,.xlsx,.txt,.zip,.rar,application/pdf,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document,application/vnd.ms-powerpoint,application/vnd.openxmlformats-officedocument.presentationml.presentation,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/plain,application/zip,application/x-zip-compressed,application/x-rar-compressed,application/vnd.rar" ref="messageDocumentFileInput">
    </div>
</template>

<style scoped>
.chat-composer-shell {
    --chat-composer-padding: 0.5rem max(0.75rem, var(--mobile-safe-right, env(safe-area-inset-right, 0px))) 0 max(0.75rem, var(--mobile-safe-left, env(safe-area-inset-left, 0px)));
}
</style>

<script>
import '@/kernel/vue/components/chat/chat-composer.css';
import { useConversationDraft } from '@/kernel/vue/composables/chat/use-conversation-draft.js';
	import { defineAsyncComponent, defineComponent, ref, reactive, computed, watch, nextTick, onMounted, onUnmounted } from 'vue';
	import { useChatStore } from '@M/store/chats/chat.store.js';
    import { useChatMediaPublication } from '@/kernel/vue/composables/media-publication/index.js';
    import PublicationSelection from '@/kernel/vue/components/media/publications/PublicationSelection.vue';
    import AudioRecorder from '@/kernel/vue/components/chat/ChatVoiceRecorder.vue';
    import ChatAttachmentMenu from '@/kernel/vue/components/chat/ChatAttachmentMenu.vue';
    import ChatQuickEmojiPicker from '@/kernel/vue/components/chat/ChatQuickEmojiPicker.vue';
	import { useInputHandlers } from '@/kernel/vue/composables/input/index.js';
	import { colibriSounds } from '@/kernel/services/sounds/index.js';
	import { createChatClientUid } from '@/kernel/helpers/chat/client-uid.js';
	import { colibriEventBus } from '@/kernel/events/bus/index.js';
    import { resizeChatComposer, useChatComposerSizing } from '@/kernel/vue/composables/chat-composer/index.js';

	import PrimaryIconButton from '@M/components/inter-ui/buttons/PrimaryIconButton.vue';
	import ToastNotification from '@M/components/notifications/toast/ToastNotification.vue';
	import MessageReplyPreview from '@M/views/messenger/children/chat/parts/editor/MessageReplyPreview.vue';

	export default defineComponent({
		emits: ['typing'],
		setup: function (props, context) {
			const chatStore = useChatStore();
			const messageContentField = ref(null);
            useChatComposerSizing(messageContentField);
            const messageImageFileInput = ref(null);
            const messageVideoFileInput = ref(null);
            const messageDocumentFileInput = ref(null);
            const messageAudioFileInput = ref(null);
			const messageContent = ref('');
			const repliedMessage = ref(null);
			const { preserveInputFocus } = useInputHandlers();

			const state = reactive({
				isSubmitting: false,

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
                if (event.messageData?.chat_uuid && event.messageData.chat_uuid !== chatStore.chatId) return;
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
                    event.onQueued?.();

				}
				catch(error) {
                    if (event.onError) { event.onError(error); return; }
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
                voiceSession = null;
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

            watch([() => chatStore.chatId, () => chatStore.cacheViewerId], () => {
                voiceSession = null;
                state.audioRecorder.open = false; state.camera.open = false;
                state.attachments.open = false; state.quickEmoji.open = false;
            }, { flush: 'sync' });
            const conversationDraft = useConversationDraft(chatStore, messageContent, repliedMessage, messageContentField);
            const mediaPublication = useChatMediaPublication(chatStore, messageContent, repliedMessage, state);

            let voiceSession = null;
            const voiceTrigger = ref(null);
            const attachmentTrigger = ref(null);

            function openVoiceRecorder() {
                if (state.isSubmitting || mediaPublication.selecting.value || voiceSession) return;
                closeQuickEmoji();
                closeAttachments();
                voiceSession = mediaPublication.voiceTarget();
                state.audioRecorder.open = true;
            }

            function closeVoiceRecorder() {
                voiceSession = null;
                state.audioRecorder.open = false;
                nextTick(() => voiceTrigger.value?.$el?.focus({ preventScroll: true }));
            }

            function voiceRecorderError(message) {
                toastError(message);
                closeVoiceRecorder();
            }

            function sendVoiceRecording(recording) {
                const session = voiceSession;
                if (!session) throw new Error(__t('chat.voice_conversation_changed'));
                return mediaPublication.submitVoice(session, recording, () => voiceSession === session);
            }

            function closeAttachmentMenu(restoreFocus) {
                closeAttachments();
                if (restoreFocus) attachmentTrigger.value?.$el?.focus({ preventScroll: true });
            }

            function chooseAttachment(action) {
                if (action === 'camera') return openCamera();
                if (action === 'location') return sendLocation();
                const inputs = { image: messageImageFileInput, audio: messageAudioFileInput,
                    video: messageVideoFileInput, document: messageDocumentFileInput };
                triggerFileInput(inputs[action].value);
            }

            const closeQuickEmoji = () => {
                state.quickEmoji.open = false;
            };

            const toggleQuickEmoji = () => {
                closeAttachments();
                state.quickEmoji.open = !state.quickEmoji.open;
            };

            const openQuickEmoji = () => {
                closeAttachments();
                state.quickEmoji.open = true;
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

            const preserveSendFocus = event => {
                if (document.activeElement === messageContentField.value) event.preventDefault();
            };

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
                            content: `https://www.google.com/maps?q=${latitude},${longitude}`,
                            message_type: 'location',
                            chat_id: locationChat, parent_id: locationReply?.id || null,
                        });

                        if (chatStore.chatId === locationChat && repliedMessage.value?.id === locationReply?.id) repliedMessage.value = null;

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



			return {
                messageLength: computed(() => Array.from(messageContent.value).length),
                selectingAttachments: mediaPublication.selecting,
                messageAudioFileInput, sendAudioFile, pasteAttachments, dropAttachments,
                voiceTrigger, attachmentTrigger, openVoiceRecorder, closeVoiceRecorder,
                sendVoiceRecording, voiceRecorderError, chooseAttachment, closeAttachmentMenu,
                selectedPublicationMedia: mediaPublication.selections,
                removePublicationMedia: mediaPublication.remove,
				state: state,
				messageContent: messageContent,
				submitForm: submitForm,
                preserveSendFocus,
				repliedMessage: repliedMessage,
                messageContentField: messageContentField,
                messageImageFileInput: messageImageFileInput,
                messageVideoFileInput: messageVideoFileInput,
                messageDocumentFileInput: messageDocumentFileInput,
				messageInputHandler: messageInputHandler,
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
                openQuickEmoji: openQuickEmoji,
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
            ChatAttachmentMenu,
			PrimaryIconButton: PrimaryIconButton,
			ToastNotification: ToastNotification,
			MessageReplyPreview: MessageReplyPreview,


            AudioRecorder: AudioRecorder,
            CameraCapture: defineAsyncComponent(() => import('@/kernel/vue/components/media/camera/CameraCapture.vue')),
		}
	});
</script>
