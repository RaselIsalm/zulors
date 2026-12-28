<template>
    <div v-bind:class="postHasMedia && (PostTypeUtils.isVideo(currentPostType) || PostTypeUtils.isPicture(currentPostType)) ? 'h-[calc(100dvh-3rem)] max-h-[56rem]' : 'max-h-[calc(100dvh-3rem)]'" class="flex min-h-0 flex-col overflow-hidden leading-none"
        v-on:drop.prevent="handleFileDrop"
		v-on:dragenter.prevent="state.isDragging = true"
		v-on:dragover.prevent="state.isDragging = true">
        <form class="flex min-h-0 flex-1 flex-col overflow-hidden" v-on:submit.prevent="submitForm">
            <div v-bind:class="postHasMedia && PostTypeUtils.isPicture(currentPostType) ? 'flex-1 min-h-0 overflow-y-auto overscroll-contain' : postHasMedia && PostTypeUtils.isVideo(currentPostType) ? 'flex-none' : 'flex-1'" class="flex min-h-0 flex-col px-5 pb-3 pt-6">
                <div class="flex gap-2.5">
                    <div class="shrink-0">
                        <AvatarSmall v-bind:avatarSrc="userData.avatar_url"></AvatarSmall>
                    </div>
                    <div class="flex-1 pb-2">
                        <div class="mb-1">
                            <h4 class="text-par-m font-semibold text-lab-pr2">
                                {{ userData.name }}
                            </h4>
                        </div>
                        <textarea
                            v-on:paste="onMediaPaste"
                            v-on:input="textInputHandler"
                            ref="postTextInputField"
                            v-model="postData.content"
                            class="resize-none w-full min-h-[80px] max-h-[16dvh] overflow-y-auto leading-5 bg-transparent text-par-l text-lab-pr2 pr-4 outline-hidden placeholder:font-light placeholder:text-par-l pt-0.5"
                        v-bind:placeholder="postTextInputPlaceholder"></textarea>

                        <template v-if="state.emojisMenu.status">
                            <div class="relative">
                                <div class="absolute top-full left-0 w-80 z-50">
                                    <EmojisPicker
                                        v-on:pick="insertPostEmoji"
                                    v-on:close="state.emojisMenu.close"></EmojisPicker>
                                </div>
                            </div>
                        </template>
                    </div>
                    <div class="shrink-0 opacity-90">
                        <EmojisPickerButton v-on:click.stop="state.emojisMenu.open" v-longpress:500="state.emojisMenu.open"></EmojisPickerButton>
                    </div>
                </div>
                <div v-if="isAiGeneratedPost" class="block mb-3">
                    <div class="text-cap-s text-lab-sc font-medium">
                        {{ $t('labels.ai_generated') }}
                    </div>
                </div>
                <MentionsPicker
                    v-on:select="selectMention"
                classes="absolute top-0 left-0 w-80 z-50 border border-bord-pr rounded-lg popup-background-tr"></MentionsPicker>
                <template v-if="state.isDragging">
                    <MediaFileDropper v-on:click="state.isDragging = false"></MediaFileDropper>
                </template>
                <template v-else>
                    <div v-if="postHasMedia" v-bind:class="PostTypeUtils.isPicture(currentPostType) ? 'mb-3 flex-none' : PostTypeUtils.isVideo(currentPostType) ? '-mx-5 mb-3 flex w-[calc(100%+2.5rem)] flex-none justify-center overflow-hidden' : 'mb-3 min-h-0 max-h-[46dvh] shrink-0 overflow-hidden'">
                        <template v-if="PostTypeUtils.isImage(currentPostType)">
                            <div class="overflow-hidden">
                                <div class="grid grid-cols-3 gap-1">
                                    <div v-for="mediaItem in postMedia" v-bind:key="mediaItem.preview_key || mediaItem.id" class="relative aspect-square overflow-hidden rounded-md border border-bord-card">
                                        <MediaBlurOverlay v-if="mediaItem.deleted"></MediaBlurOverlay>

                                        <div v-else-if="! isEditingPost" class="absolute right-2 top-2 z-20 inline-block">
                                            <MediaDeleteButton v-on:click.stop="deletePostMedia(mediaItem)"></MediaDeleteButton>
                                        </div>

                                        <img v-bind:src="mediaItem.preview_url || mediaItem.source_url" class="size-full object-cover bg-fill-tr" alt="Image">
                                    </div>
                                </div>
                            </div>
                        </template>
                        <template v-else-if="PostTypeUtils.isVideo(currentPostType)">
                            <PostVideoPreview
                                v-for="mediaItem in postMedia" v-bind:key="mediaItem.preview_key || mediaItem.id"
                                v-bind:mediaItem="mediaItem"
                                v-bind:canDelete="! isEditingPost && ! videoUploadActive"
                            v-on:delete="deletePostMedia"></PostVideoPreview>
                        </template>
                        <template v-else-if="PostTypeUtils.isGif(currentPostType)">
                            <PostGifPreview v-bind:canDelete="! isEditingPost" v-bind:postMedia="postMedia" v-on:delete="deletePostMedia"></PostGifPreview>
                        </template>
                        <template v-else-if="PostTypeUtils.isDocument(currentPostType) || PostTypeUtils.isAudio(currentPostType)">
                            <PostDocumentPreview v-bind:canDelete="! isEditingPost" v-bind:postMedia="postMedia" v-on:delete="deletePostMedia"></PostDocumentPreview>
                        </template>
                    </div>
                    <div v-else-if="postHasPoll && ! isEditingPost" class="block mb-3">
                        <PostPollForm v-on:remove="deletePostPoll"></PostPollForm>
                    </div>
                    <div v-else-if="postHasLinkSnapshot" class="block mb-3">
                        <PostLinkSnapshotPreview
                            v-bind:canDelete="! isEditingPost"
                            v-bind:key="postLinkSnapshot.id"
                            v-on:delete="deletePostLinkSnapshot"
                        v-bind:linkSnapshot="postLinkSnapshot"></PostLinkSnapshotPreview>
                    </div>
                    <div v-if="postHasQuotedPost" class="block mb-3">
                        <PublicationQuote v-bind:quotedPost="quotedPost" v-bind:key="quotedPost.id"></PublicationQuote>
                    </div>
                </template>
            </div>
            <div class="shrink-0 pb-4 px-5 pt-3">
                <div class="flex items-center mb-5 gap-2.5">
                    <template v-if="! isEditingPost">
                        <div ref="mainMenuAnchor" class="shrink-0 inline-flex relative">
                            <MediaCreateButton v-on:click.stop="openMainMenu" iconName="plus" iconType="solid" ariaLabel="Add media"></MediaCreateButton>

                            <Teleport to="body">
                            <div ref="mainMenuPanel" v-bind:style="mainMenuPosition" class="fixed z-[10000] w-96 max-w-[calc(100vw-1.5rem)] max-h-[calc(100dvh-1.5rem)] overflow-y-auto overscroll-contain" v-if="state.mainMenu.status">
                                <RichMenu v-outside-click="state.mainMenu.close" v-on:click="state.mainMenu.close">
                                    <RichMenuItem
                                        v-on:click="selectImage"
                                        v-bind:disabled="postMediaButtonStatus(PostType.IMAGE)"
                                        iconName="image-05"
                                        v-bind:title="$t('editor.main_menu.image.title')"
                                    v-bind:description="$t('editor.main_menu.image.description')"></RichMenuItem>
                                    <RichMenuItem
                                        v-on:click="selectVideo"
                                        v-bind:disabled="postMediaButtonStatus(PostType.VIDEO)"
                                        iconName="video-recorder"
                                        v-bind:title="$t('editor.main_menu.video.title')"
                                    v-bind:description="$t('editor.main_menu.video.description')"></RichMenuItem>
                                    <RichMenuItem
                                        v-on:click="createPoll"
                                        v-bind:disabled="postMediaButtonStatus(PostType.POLL)"
                                        iconName="bar-chart-12"
                                        v-bind:title="$t('editor.main_menu.poll.title')"
                                    v-bind:description="$t('editor.main_menu.poll.description')"></RichMenuItem>
                                    <RichMenuItem
                                        v-on:click="selectAudio"
                                        v-bind:disabled="postMediaButtonStatus(PostType.AUDIO)"
                                        iconName="music-note-01"
                                        v-bind:title="$t('editor.main_menu.audio.title')"
                                    v-bind:description="$t('editor.main_menu.audio.description')"></RichMenuItem>
                                    <RichMenuItem
                                        v-on:click="selectDocument"
                                        v-bind:disabled="postMediaButtonStatus(PostType.DOCUMENT)"
                                        iconName="sticker-square"
                                        v-bind:title="$t('editor.main_menu.document.title')"
                                    v-bind:description="$t('editor.main_menu.document.description')"></RichMenuItem>
                                    <RichMenuItem
                                        v-on:click="state.recorderMenu.open"
                                        v-bind:disabled="postMediaButtonStatus(PostType.RECORDING)"
                                        iconName="recording-02"
                                        iconType="line"
                                        v-bind:title="$t('editor.main_menu.recording.title')"
                                        trailingIconName="microphone-01"
                                    v-bind:description="$t('editor.main_menu.recording.description')"></RichMenuItem>
                                    <RichMenuItem
                                        v-on:click.stop="state.gifMenu.open(); state.mainMenu.close();"
                                        v-bind:disabled="postMediaButtonStatus(PostType.GIF)"
                                        iconName="gif"
                                        iconType="line"
                                        v-bind:title="$t('editor.main_menu.gif.title')"
                                    v-bind:description="$t('editor.main_menu.gif.description')"></RichMenuItem>
                                </RichMenu>
                            </div>
                            </Teleport>
                            <template v-if="state.recorderMenu.status">
                                <div class="absolute top-full left-0 w-80">
                                    <PostRecordingForm v-on:uploaded="onAudioRecorded" v-on:close="state.recorderMenu.close"></PostRecordingForm>
                                </div>
                            </template>

                            <template v-if="state.gifMenu.status">
                                <div class="absolute top-full left-0 w-80 z-50">
                                    <PostGifForm v-outside-click="state.gifMenu.close" v-on:select="selectGif"></PostGifForm>
                                </div>
                            </template>
                        </div>
                        <span class="w-px h-4 bg-bord-sc"></span>
                    </template>
                    <div class="shrink-0 inline-flex relative">
                        <MediaCreateButton v-on:click="openCheatSheetPanel" iconName="type-01"></MediaCreateButton>
                    </div>
                    <template v-if="! isEditingPost">
                        <span class="w-px h-4 bg-bord-sc"></span>
                        <div class="shrink-0 inline-flex relative">
                            <MediaCreateButton v-on:click.stop="state.moreMenu.open" iconName="circle-dots"></MediaCreateButton>

                            <div class="absolute top-full left-0 z-50" v-if="state.moreMenu.status">
                                <DropdownMenu v-outside-click="state.moreMenu.close" v-on:click="state.moreMenu.close">
                                    <DropdownMenuItem v-on:click="markPostAsSensitive" iconName="alert-triangle" v-bind:textLabel="(isSensitivePost ? $t('editor.unmark_sensitive') : $t('editor.mark_sensitive'))"></DropdownMenuItem>
                                    <DropdownMenuItem v-on:click="markPostAsAiGenerated" iconName="cpu-chip-02" v-bind:textLabel="(isAiGeneratedPost ? $t('editor.unmark_ai_generated') : $t('editor.mark_ai_generated'))"></DropdownMenuItem>
                                    <Border/>
                                    <a v-bind:href="$link('guide_links.publication_rules')" target="_blank">
                                        <DropdownMenuItem
                                            iconName="arrow-up-right"
                                        v-bind:textLabel="$t('editor.publication_guidelines')"></DropdownMenuItem>
                                    </a>
                                </DropdownMenu>
                            </div>
                        </div>
                    </template>
                    <template v-if="(state.postMediaUploadProgress || state.videoUploadStage === 'uploading') && ! isEditingPost">
                        <span class="w-px h-4 bg-bord-sc"></span>
                        <div class="shrink-0 inline-flex">
                            <span class="inline-flex text-par-s items-center gap-2 text-lab-sc leading-none disabled:opacity-60">
                                <span class="text-brand-900">{{ $t('labels.uploading') }} <span class="inline-block w-8">{{ state.postMediaUploadProgress }}%</span></span>
                            </span>
                        </div>
                    </template>

                    <div class="ml-auto">
                        <PrimaryTextButton buttonRole="marginal" buttonType="submit" v-bind:loading="state.postSubmitting" v-bind:isDisabled="submitButtonStatus" v-bind:buttonText="submitButtonText"></PrimaryTextButton>
                    </div>
                </div>
                <div v-if="! isEditingPost" class="block leading-normal">
                    <div class="w-10/12">
                        <PublicationAudience v-if="isLocalPublication" />
                        <p v-else-if="userData.is_author" class="text-par-s text-lab-sc">
                            {{ $t('editor.post_privacy') }}
                        </p>
                        <p v-else class="text-par-s text-lab-sc">
                            {{ $t('editor.post_author_note') }} <a v-bind:href="$getRoute('become_author')" class="hover:underline text-brand-900">{{ $t('labels.learn_more') }}</a>
                        </p>
                    </div>
                </div>
            </div>
            <div class="hidden">
                <input v-on:change="onImageSelect" type="file" accept="image/*" multiple ref="postImageFileInput">
                <input v-on:change="onVideoSelect" type="file" accept="video/*" ref="postVideoFileInput">
                <input v-on:change="onDocumentSelect" type="file" ref="postDocumentFileInput">
                <input v-on:change="onAudioSelect" type="file" accept="audio/*" ref="postAudioFileInput">
            </div>
        </form>
        <SensitivePostTape v-if="isSensitivePost"></SensitivePostTape>
    </div>
</template>

<script>
    import { defineComponent, defineAsyncComponent, onMounted, onBeforeUnmount, ref, reactive, computed, nextTick, watch } from 'vue';
    import { useMediaPublication } from '@/kernel/vue/composables/media-publication/index.js';
    import PublicationAudience from '@/kernel/vue/components/media/publications/PublicationAudience.vue';
    import { PostTypeUtils, PostType } from '@/kernel/enums/post/post.type.js';

    import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
    import { colibriEventBus } from '@/kernel/events/bus/index.js';
    import { imagePasteHandler } from '@/kernel/events/image-paste/index.js';
    import { applyVideoPresentationMetadata, buildVideoPresentationMetadata, readVideoFileMetadata } from '@/kernel/services/media/video-metadata.js';
    import { captureVideoPoster } from '@/kernel/services/media/video-poster.js';
    import { mergePostMediaPreviews } from '@/kernel/services/media/post-media-preview.js';
    import { createMultipartUploadProgress, uploadMultipartPartsAdaptive } from '@/kernel/services/media/multipart-upload-progress.js';
    import { queueMetric } from '@/kernel/services/performance/index.js';
    import { useCheatSheet } from '@D/core/composables/cheat-sheet/index.js';
    import { useInputHandlers } from '@/kernel/vue/composables/input/index.js';
    import { useAuthStore } from '@D/store/auth/auth.store.js';
    import { useTimelineStore } from '@D/store/timeline/timeline.store.js';
    import { usePostEditorStore } from '@D/store/timeline/editor.store.js';
    import { useMenu } from '@/kernel/vue/composables/menu/index.js';

    import DropdownButton from '@D/components/general/dropdowns/parts/DropdownButton.vue';

    import PrimaryTextButton from '@D/components/inter-ui/buttons/PrimaryTextButton.vue';
    import MediaCreateButton from '@D/components/timeline/editor/buttons/MediaCreateButton.vue';
    import EmojisPickerButton from '@D/components/timeline/editor/buttons/EmojisPickerButton.vue';

    import MentionsPicker from '@D/components/mentions/MentionsPicker.vue';
    import DropdownMenu from '@D/components/general/dropdowns/parts/DropdownMenu.vue';
    import DropdownMenuItem from '@D/components/general/dropdowns/parts/DropdownMenuItem.vue';
    import AvatarSmall from '@D/components/general/avatars/AvatarSmall.vue';
    import RichMenu from '@D/components/general/rich-menu/RichMenu.vue';
    import RichMenuItem from '@D/components/general/rich-menu/RichMenuItem.vue';

    export default defineComponent({
        setup: function(props, context) {
            const postImageFileInput = ref(null);
            const postDocumentFileInput = ref(null);
            const postVideoFileInput = ref(null);
            const postAudioFileInput = ref(null);
            const postTextInputField = ref('');
            const mainMenuAnchor = ref(null);
            const mainMenuPanel = ref(null);
            const mainMenuPosition = reactive({ left: '12px', top: '12px' });
            const ignoredLinkSnapshots = ref([]);

            const { openCheatSheetPanel } = useCheatSheet();
            const { autoResize, insertSymbolAtCaret, matchMention, matchLink, completeText } = useInputHandlers();

            const authStore = useAuthStore();
            const timelineStore = useTimelineStore();
            const postEditorStore = usePostEditorStore();
            const userData = computed(() => {
                return authStore.userData;
            });

            const postData = computed(() => {
                return postEditorStore.draftPost;
            });
            const publication = useMediaPublication('post');

            const state = reactive({
                postSubmitting: false,
                postMediaUploadProgress: 0,
                directVideoUploadReady: false,
                videoUploadFailed: false,
                videoUploadStage: null,
                localMediaPreviews: [],
                isDragging: false,
                isLinkPreviewing: false,
                isFetchingLinkPreview: false,
                moreMenu: useMenu(),
                emojisMenu: useMenu(),
                recorderMenu: useMenu(),
                gifMenu: useMenu(),
                mainMenu: useMenu()
            });

            const postMedia = computed(() => {
                if(publication.selections.value.length) return publication.selections.value;
                const serverMedia = postData.value.relations?.media || [];

                return mergePostMediaPreviews(serverMedia, state.localMediaPreviews);
            });
            const updateMainMenuPosition = () => {
                if(typeof window === 'undefined' || ! state.mainMenu.status || ! mainMenuAnchor.value || ! mainMenuPanel.value) return;

                const anchorBounds = mainMenuAnchor.value.getBoundingClientRect();
                const panelBounds = mainMenuPanel.value.getBoundingClientRect();
                const margin = 12;
                const gap = 8;
                const left = Math.max(margin, Math.min(anchorBounds.left, window.innerWidth - panelBounds.width - margin));
                let top = anchorBounds.bottom + gap;

                if(top + panelBounds.height > window.innerHeight - margin) {
                    top = Math.max(margin, anchorBounds.top - panelBounds.height - gap);
                }

                mainMenuPosition.left = `${left}px`;
                mainMenuPosition.top = `${top}px`;
            };

            const openMainMenu = async () => {
                if(state.mainMenu.status) {
                    state.mainMenu.close();
                    return;
                }

                state.mainMenu.open();
                await nextTick();
                updateMainMenuPosition();
            };

            watch(() => state.mainMenu.status, async (isOpen) => {
                if(! isOpen) return;
                await nextTick();
                updateMainMenuPosition();
            });

            const submitButtonStatus = computed(() => {
                return publication.selecting.value || state.postSubmitting || Boolean(state.postMediaUploadProgress) || postEditorStore.videoUploadActive || state.videoUploadFailed;
            });

            const textInputHandler = function() {
                const mentionMatch = matchMention(postTextInputField.value);

                if(mentionMatch) {
                    colibriEventBus.emit('editor:mention-input', mentionMatch.username);
                }

                if(! postEditorStore.isEditingPost && ! state.isLinkPreviewing && ! state.isFetchingLinkPreview) {
                    const linkMatch = matchLink(postTextInputField.value);

                    if(PostTypeUtils.isText(postData.value.type) && linkMatch && ! ignoredLinkSnapshots.value.includes(linkMatch)) {
                        // If the link has already been previewed and ignored, don't preview it again
                        // This is to prevent spamming the API with the same link over and over

                        state.isFetchingLinkPreview = true;

                        colibriAPI().postEditor().with({
                            url: linkMatch
                        }).sendTo('link/preview').then((response) => {

                            // Using nextTick to ensure reactivity updates are processed
                            nextTick(() => {
                                postEditorStore.setLinkSnapshot(response.data.data);
                            });

                            state.isLinkPreviewing = true;
                            state.isFetchingLinkPreview = false;
                        }).catch((error) => {
                            state.isLinkPreviewing = false;
                            state.isFetchingLinkPreview = false;
                        });
                    }
                }

                if(postTextInputField.value.value.length <= 10) {
                    postEditorStore.preservedPostData = {};
                }

                autoResize(postTextInputField.value);
            }

            const resetFileInputTags = () => {
                if(postImageFileInput.value) {
                    postImageFileInput.value.value = '';
                }

                if(postDocumentFileInput.value) {
                    postDocumentFileInput.value.value = '';
                }

                if(postVideoFileInput.value) {
                    postVideoFileInput.value.value = '';
                }

                if(postAudioFileInput.value) {
                    postAudioFileInput.value.value = '';
                }
            }

            onMounted(async function() {
                if(typeof window !== 'undefined') {
                    window.addEventListener('resize', updateMainMenuPosition);
                    window.addEventListener('scroll', updateMainMenuPosition, true);
                }
                await postEditorStore.fetchDraftPost();
            });

            const clearLocalMediaPreviews = () => {
                state.localMediaPreviews.forEach((mediaItem) => {
                    if(mediaItem.preview_url) {
                        URL.revokeObjectURL(mediaItem.preview_url);
                    }
                });

                state.localMediaPreviews = [];
            }

            const createLocalMediaPreview = (mediaFile, type = 'image') => {
                if(! ['image', 'video'].includes(type)) {
                    return null;
                }

                const previewUrl = URL.createObjectURL(mediaFile);

                return {
                    id: `local-${Date.now()}-${Math.random().toString(36).slice(2)}`,
                    deleted: false,
                    is_local_preview: true,
                    type: type,
                    source_url: previewUrl,
                    preview_url: previewUrl,
                    thumbnail_url: '',
                    metadata: {
                        duration: 0
                    }
                };
            }

            onBeforeUnmount(() => {
                if(typeof window !== 'undefined') {
                    window.removeEventListener('resize', updateMainMenuPosition);
                    window.removeEventListener('scroll', updateMainMenuPosition, true);
                }
                clearLocalMediaPreviews();
            });

            const getFileExtension = (mediaFile) => {
                return (mediaFile.name?.split('.').pop() || '').toLowerCase();
            }

            const getUploadResponseData = (response) => {
                return response?.data?.data || {};
            }

            const normalizePartETag = (etag) => {
                return String(etag || '').trim();
            }

            const defaultDirectUploadStallTimeoutMs = 0;
            const defaultDirectUploadFirstProgressTimeoutMs = 0;

            const normalizeUploadProgress = (progress) => {
                return Math.max(0, Math.min(100, Math.round(Number(progress || 0))));
            }

            const syncUploadMedia = (uploadData, mediaData) => {
                if(! mediaData) {
                    return;
                }

                uploadData.media = mediaData;
                timelineStore.setPostMedia(mediaData);
                colibriEventBus.emit('timeline:media-updated', mediaData);
            }

            const syncUploadMediaProgress = (uploadData, progress) => {
                if(! uploadData?.media) {
                    return;
                }

                const normalizedProgress = normalizeUploadProgress(progress);
                const mediaMetadata = uploadData.media.metadata || {};
                const uploadState = normalizedProgress > 0
                    ? (mediaMetadata.upload_state === 'uploaded' ? 'uploaded' : 'uploading')
                    : (mediaMetadata.upload_state || 'waiting_for_upload');

                syncUploadMedia(uploadData, {
                    ...uploadData.media,
                    metadata: {
                        ...mediaMetadata,
                        upload_state: uploadState,
                        upload_progress: normalizedProgress,
                        upload_progress_updated_at: new Date().toISOString()
                    }
                });
            }

            const uploadDirectRequest = (requestMethod, uploadUrl, uploadHeaders, payload, onProgress, options = {}) => {
                return new Promise((resolve, reject) => {
                    const request = new XMLHttpRequest();
                    const stallTimeoutMs = Number(options.stallTimeoutMs ?? defaultDirectUploadStallTimeoutMs);
                    const firstProgressTimeoutMs = Number(options.firstProgressTimeoutMs ?? defaultDirectUploadFirstProgressTimeoutMs);
                    const uploadTotalBytes = Math.max(0, Number(options.totalBytes || 0));
                    let settled = false;
                    let stallTimerId = null;
                    let firstProgressTimerId = null;
                    let hasUploadProgressStarted = false;
                    let lastUploadedBytes = 0;
                    let lastUploadTotalBytes = uploadTotalBytes;

                    const createUploadError = (message, options = {}) => {
                        const error = new Error(message);
                        const totalBytes = Math.max(0, Number(lastUploadTotalBytes || uploadTotalBytes || 0));

                        error.uploadLoadedBytes = Math.max(0, Number(lastUploadedBytes || 0));
                        error.uploadTotalBytes = totalBytes;
                        error.uploadReachedTarget = totalBytes > 0 && error.uploadLoadedBytes >= totalBytes;
                        error.canVerifyWithServer = error.uploadReachedTarget && options.canVerifyWithServer !== false;

                        return error;
                    }

                    const clearUploadTimers = () => {
                        if(stallTimerId) {
                            clearTimeout(stallTimerId);
                            stallTimerId = null;
                        }

                        if(firstProgressTimerId) {
                            clearTimeout(firstProgressTimerId);
                            firstProgressTimerId = null;
                        }
                    }

                    const failRequest = (error) => {
                        if(settled) {
                            return;
                        }

                        settled = true;
                        clearUploadTimers();

                        try {
                            request.abort();
                        }
                        catch (abortError) {
                            //
                        }

                        reject(error);
                    }

                    const finishRequest = (value) => {
                        if(settled) {
                            return;
                        }

                        settled = true;
                        clearUploadTimers();
                        resolve(value);
                    }

                    const resetStallTimer = () => {
                        if(stallTimeoutMs < 1) {
                            return;
                        }

                        if(stallTimerId) {
                            clearTimeout(stallTimerId);
                        }

                        stallTimerId = setTimeout(() => {
                            failRequest(createUploadError('Direct upload stalled. Retrying...'));
                        }, stallTimeoutMs);
                    }

                    const startFirstProgressTimer = () => {
                        if(firstProgressTimeoutMs < 1) {
                            return;
                        }

                        firstProgressTimerId = setTimeout(() => {
                            if(! hasUploadProgressStarted) {
                                const error = createUploadError('Direct upload did not start. Retrying through app...', {
                                    canVerifyWithServer: false
                                });
                                error.skipDirectUploadRetry = true;

                                failRequest(error);
                            }
                        }, firstProgressTimeoutMs);
                    }

                    request.open(requestMethod, uploadUrl, true);

                    if(options.requestTimeoutMs || options.timeoutMs) {
                        request.timeout = options.requestTimeoutMs || options.timeoutMs;
                    }

                    Object.entries(uploadHeaders || {}).forEach(([header, value]) => {
                        request.setRequestHeader(header, value);
                    });

                    request.upload.onprogress = (event) => {
                        const progressTotal = event.lengthComputable ? event.total : uploadTotalBytes;

                        lastUploadedBytes = Math.max(lastUploadedBytes, Number(event.loaded || 0));
                        lastUploadTotalBytes = Math.max(lastUploadTotalBytes, Number(progressTotal || 0));

                        if(Number(event.loaded || 0) > 0) {
                            hasUploadProgressStarted = true;

                            if(firstProgressTimerId) {
                                clearTimeout(firstProgressTimerId);
                                firstProgressTimerId = null;
                            }
                        }

                        resetStallTimer();

                        if(progressTotal > 0 && typeof onProgress === 'function') {
                            onProgress(event.loaded, progressTotal);
                        }
                    };

                    request.onload = () => {
                        if(request.status >= 200 && request.status < 300) {
                            if(uploadTotalBytes > 0 && typeof onProgress === 'function') {
                                onProgress(uploadTotalBytes, uploadTotalBytes);
                            }

                            finishRequest({
                                etag: normalizePartETag(request.getResponseHeader('ETag'))
                            });
                        }

                        else {
                            failRequest(createUploadError(`Direct upload failed with status ${request.status}`, {
                                canVerifyWithServer: false
                            }));
                        }
                    };

                    request.onerror = () => {
                        failRequest(createUploadError('Direct upload failed'));
                    };

                    request.ontimeout = () => {
                        failRequest(createUploadError('Direct upload timed out'));
                    };

                    request.onabort = () => {
                        failRequest(createUploadError('Direct upload was cancelled'));
                    };

                    resetStallTimer();
                    startFirstProgressTimer();
                    request.send(payload);
                });
            }

            const retryDirectUpload = async (callback, attempts = 3) => {
                let lastError = null;

                for(let attempt = 1; attempt <= attempts; attempt++) {
                    try {
                        return await callback(attempt);
                    }
                    catch (error) {
                        lastError = error;

                        if(error?.skipDirectUploadRetry) {
                            break;
                        }

                        if(attempt < attempts) {
                            await new Promise((resolve) => setTimeout(resolve, attempt * 1000));
                        }
                    }
                }

                throw lastError || new Error('Direct upload failed');
            }

            const createDirectUploadProgressReporter = (uploadData) => {
                let lastProgress = -1;
                let lastReportedAt = 0;
                let isReporting = false;
                let pendingProgress = null;

                const flushProgress = () => {
                    if(isReporting || pendingProgress === null) {
                        return;
                    }

                    const progressToReport = pendingProgress;
                    pendingProgress = null;
                    isReporting = true;

                    colibriAPI().postEditor().with({
                        media_id: uploadData.media.id,
                        uid: uploadData.uid,
                        upload_progress: progressToReport
                    }).sendTo('media/video/direct/progress').then((response) => {
                        syncUploadMedia(uploadData, getUploadResponseData(response).media);
                    }).catch(() => {}).finally(() => {
                        isReporting = false;
                        flushProgress();
                    });
                }

                return (progress, options = {}) => {
                    if(! uploadData?.media?.id || ! uploadData?.uid) {
                        return;
                    }

                    const normalizedProgress = normalizeUploadProgress(progress);
                    const nowTimestamp = Date.now();

                    syncUploadMediaProgress(uploadData, normalizedProgress);

                    if(! options.force && normalizedProgress < 100 && (normalizedProgress - lastProgress) < 2 && (nowTimestamp - lastReportedAt) < 2000) {
                        return;
                    }

                    lastProgress = normalizedProgress;
                    lastReportedAt = nowTimestamp;
                    pendingProgress = normalizedProgress;
                    flushProgress();
                };
            }

            const reportDirectUploadFailure = (uploadData, progress = 0) => {
                if(! uploadData?.media?.id || ! uploadData?.uid) {
                    return Promise.resolve();
                }

                return colibriAPI().postEditor().with({
                    media_id: uploadData.media.id,
                    uid: uploadData.uid,
                    upload_progress: normalizeUploadProgress(progress),
                    upload_state: 'failed'
                }).sendTo('media/video/direct/progress').then((response) => {
                    syncUploadMedia(uploadData, getUploadResponseData(response).media);
                }).catch(() => {});
            }

            const uploadFileToDirectUrl = async (uploadData, mediaFile, onProgress) => {
                try {
                    return await retryDirectUpload(() => {
                        const requestMethod = uploadData.upload_method || 'POST';
                        const uploadType = uploadData.upload_type || 'form';

                        if(uploadType === 'raw' || requestMethod === 'PUT') {
                            return uploadDirectRequest(requestMethod, uploadData.upload_url, uploadData.upload_headers, mediaFile, (loaded, total) => {
                                const uploadTotal = Math.max(1, total || mediaFile.size);
                                onProgress(Math.round((loaded / uploadTotal) * 100));
                            }, {
                                requestTimeoutMs: 60 * 60 * 1000,
                                totalBytes: mediaFile.size,
                                stallTimeoutMs: Number(uploadData.upload_stall_timeout_ms || defaultDirectUploadStallTimeoutMs),
                                firstProgressTimeoutMs: defaultDirectUploadFirstProgressTimeoutMs
                            });
                        }

                        const formData = new FormData();
                        formData.append('file', mediaFile);

                        return uploadDirectRequest(requestMethod, uploadData.upload_url, uploadData.upload_headers, formData, (loaded, total) => {
                            const uploadTotal = Math.max(1, total || mediaFile.size);
                            onProgress(Math.round((loaded / uploadTotal) * 100));
                        }, {
                            requestTimeoutMs: 60 * 60 * 1000,
                            totalBytes: mediaFile.size,
                            stallTimeoutMs: Number(uploadData.upload_stall_timeout_ms || defaultDirectUploadStallTimeoutMs),
                            firstProgressTimeoutMs: defaultDirectUploadFirstProgressTimeoutMs
                        });
                    }, 5);
                }
                catch (error) {
                    const requestMethod = uploadData.upload_method || 'POST';
                    const uploadType = uploadData.upload_type || 'form';

                    if((uploadType === 'raw' || requestMethod === 'PUT') && error?.canVerifyWithServer) {
                        return {
                            etag: ''
                        };
                    }

                    throw error;
                }
            }

            const uploadMultipartFileToDirectUrl = async (uploadData, mediaFile, onProgress) => {
                const parts = Array.isArray(uploadData.parts) ? uploadData.parts : [];
                const completedParts = [];
                const uploadConcurrency = Math.min(4, Math.max(1, Number(uploadData.upload_concurrency || 4)));
                let shouldBypassDirectUpload = false;

                const updateMultipartProgress = createMultipartUploadProgress(mediaFile.size, onProgress);

                const uploadPart = async (part) => {
                    const partStart = Number(part.start || 0);
                    const partEnd = Number(part.end || Math.min(mediaFile.size, partStart + Number(uploadData.part_size || 0)));
                    const partBlob = mediaFile.slice(partStart, partEnd);

                    let result = null;
                    let directUploadError = null;
                    let directLoadedBytes = 0;

                    if(! shouldBypassDirectUpload) {
                        result = await retryDirectUpload(() => {
                            return uploadDirectRequest(part.upload_method || 'PUT', part.upload_url, part.upload_headers || {}, partBlob, (loaded) => {
                                directLoadedBytes = Math.max(directLoadedBytes, Number(loaded || 0));
                                updateMultipartProgress(part.part_number, loaded, partBlob.size);
                            }, {
                                requestTimeoutMs: 60 * 60 * 1000,
                                totalBytes: partBlob.size,
                                stallTimeoutMs: Number(uploadData.upload_stall_timeout_ms || defaultDirectUploadStallTimeoutMs),
                                firstProgressTimeoutMs: defaultDirectUploadFirstProgressTimeoutMs
                            });
                        }, 5).catch((error) => {
                            directUploadError = error;

                            if(error?.skipDirectUploadRetry) {
                                shouldBypassDirectUpload = true;
                            }

                            return null;
                        });
                    }

                    if(result) {
                        updateMultipartProgress(part.part_number, partBlob.size, partBlob.size);
                    }
                    else {
                        const directUploadLikelyReachedR2 = Boolean(directUploadError?.canVerifyWithServer) || directLoadedBytes >= partBlob.size;

                        if(! directUploadLikelyReachedR2) {
                            throw directUploadError || new Error('Direct video upload was interrupted. Please retry so the video can upload through the fast path.');
                        }

                        // Let the server verify R2 parts when browsers lose the final
                        // response after the chunk already reached R2.
                        updateMultipartProgress(part.part_number, partBlob.size, partBlob.size);
                    }

                    completedParts.push({
                        part_number: part.part_number,
                        etag: result?.etag || ''
                    });

                }

                await uploadMultipartPartsAdaptive(parts, uploadConcurrency, uploadPart);

                return completedParts.sort((firstPart, secondPart) => {
                    return firstPart.part_number - secondPart.part_number;
                });
            }

            const uploadPostVideoDirectly = async (mediaFile) => {
                if(! mediaFile) {
                    return false;
                }
                const uploadRequestedAt = performance.now();

                state.directVideoUploadReady = false;
                state.videoUploadFailed = false;
                postEditorStore.setVideoUploadActive(true);

                const localPreview = createLocalMediaPreview(mediaFile, 'video');
				const posterPromise = typeof captureVideoPoster === 'function' ? captureVideoPoster(mediaFile) : Promise.resolve('');
                let uploadData = null;
				let uploadFile = mediaFile;
				const presentationMetadata = buildVideoPresentationMetadata(mediaFile.width, mediaFile.height, mediaFile.duration_seconds);

                if(localPreview) {
                    clearLocalMediaPreviews();
                    state.localMediaPreviews.push(localPreview);
					posterPromise.then((poster) => {
						if (poster) localPreview.thumbnail_url = poster;
					}).catch(() => {});
                }

                try {
					state.postMediaUploadProgress = 0;
					state.videoUploadStage = 'uploading';
					readVideoFileMetadata(mediaFile).then((metadata) => {
						const detectedMetadata = buildVideoPresentationMetadata(
							mediaFile.width || metadata.dimensions?.width,
							mediaFile.height || metadata.dimensions?.height,
							mediaFile.duration_seconds || metadata.duration_seconds
						);
						if(localPreview && Object.keys(detectedMetadata).length) {
							applyVideoPresentationMetadata(localPreview, detectedMetadata);
						}
					}).catch(() => {});
					if(localPreview && Object.keys(presentationMetadata).length) {
                        applyVideoPresentationMetadata(localPreview, presentationMetadata);
                    }

                    const response = await colibriAPI().postEditor().with({
                        name: uploadFile.name || 'video',
                        size: uploadFile.size,
                        mime: uploadFile.type || mediaFile.type || 'video/mp4',
                        extension: getFileExtension(uploadFile),
                        width: presentationMetadata.dimensions?.width || null,
                        height: presentationMetadata.dimensions?.height || null,
                        duration_seconds: presentationMetadata.duration_seconds || null
                    }).sendTo('media/video/direct/create');

                    uploadData = getUploadResponseData(response);
                    const isMultipartUpload = uploadData.upload_type === 'multipart' && Array.isArray(uploadData.parts);

                    if(! uploadData.direct_upload || (! uploadData.upload_url && ! isMultipartUpload)) {
                        throw new Error('Direct video upload is unavailable. Please try again when storage upload is available.');
                    }

                    syncUploadMedia(uploadData, uploadData.media);
                    if(localPreview) localPreview.media_id = uploadData.media?.id;
                    state.directVideoUploadReady = true;
	                    state.videoUploadStage = 'uploading';

                    const reportUploadProgress = createDirectUploadProgressReporter(uploadData);
                    reportUploadProgress(0, {
                        force: true
                    });
                    queueMetric('upload_start', performance.now() - uploadRequestedAt, {
                        category: 'uploads',
                        route: 'publication_editor'
                    });

                    let completedParts = [];

                    if(isMultipartUpload) {
                        completedParts = await uploadMultipartFileToDirectUrl(uploadData, uploadFile, (progress) => {
                            state.postMediaUploadProgress = Math.max(state.postMediaUploadProgress, normalizeUploadProgress(progress));
                            reportUploadProgress(progress);
                        });
                    }

                    else {
                        await uploadFileToDirectUrl(uploadData, uploadFile, (progress) => {
                            state.postMediaUploadProgress = Math.max(state.postMediaUploadProgress, normalizeUploadProgress(progress));
                            reportUploadProgress(progress);
                        });
                    }

                    state.postMediaUploadProgress = 100;
                    reportUploadProgress(100, {
                        force: true
                    });

                    const completionData = {
                        media_id: uploadData.media?.id,
                        uid: uploadData.uid,
                        upload_id: uploadData.upload_id,
                        parts: completedParts || []
                    };
					const thumbnailDataUrl = await posterPromise;
					if (thumbnailDataUrl) completionData.thumbnail_data_url = thumbnailDataUrl;

                    let completionError = null;
                    let completionResponse = null;

                    for(let attempt = 1; attempt <= 5; attempt++) {
                        try {
                            completionResponse = await colibriAPI().postEditor().with(completionData).sendTo('media/video/direct/complete');
                            completionError = null;
                            break;
                        }
                        catch(error) {
                            completionError = error;

                            if(attempt < 5) {
                                await new Promise((resolve) => setTimeout(resolve, attempt * 1000));
                            }
                        }
                    }

                    if(completionError) {
                        throw completionError;
                    }

                    state.postMediaUploadProgress = 100;
                    state.directVideoUploadReady = false;
                    syncUploadMedia(uploadData, getUploadResponseData(completionResponse).media);

                    await postEditorStore.fetchDraftPost({
                        preserveContent: true
                    });

                }

                catch (error) {
                    state.directVideoUploadReady = false;
                    state.videoUploadFailed = true;

                    await reportDirectUploadFailure(uploadData, state.postMediaUploadProgress);

                    toastError(error.response?.data?.message || error.message || 'Video upload could not finish. Please retry.');
                }

                finally {
                    postEditorStore.setVideoUploadActive(false);
                    state.postMediaUploadProgress = 0;
                    state.videoUploadStage = null;

                    resetFileInputTags();
                }
            }

            const uploadPostMedia = async (mediaFile, type = 'image') => {
                if (!mediaFile) return;
                try {
                    if (!postEditorStore.isEditingPost && !postData.value.relations?.media?.length && await publication.select(mediaFile)) {
                        resetFileInputTags();
                        return;
                    }
                } catch (error) { toastError(error.message); return; }
                if(type === 'video') return uploadPostVideoDirectly(mediaFile);
                toastError('Direct R2 media publishing is unavailable for this account. The file was not sent to the application server.');
                resetFileInputTags();
            }

            const getFormSubmitData = () => {
                let formData = {
                    content: postData.value.content,
                    marks: {
                        is_sensitive: postEditorStore.isSensitive,
                        is_ai_generated: postEditorStore.isAiGenerated
                    }
                };

                if(PostTypeUtils.isPoll(postData.value.type)) {
                    formData['poll_options'] = postData.value.relations.poll.choices;
                }

                if(postEditorStore.quotedPost) {
                    formData['quoted_post_id'] = postEditorStore.quotedPost.id;
                }

                return formData;
            }

            const submitForm = async () => {
                if(state.postSubmitting) return;
                if (publication.selecting.value) return;
                if (publication.selections.value.length) {
                    state.postSubmitting = true;
                    try {
                        await publication.enqueue({ ...getFormSubmitData(), privacy: postData.value.privacy || 'all', selected_user_ids: postData.value.selected_user_ids || [] });
                        publication.clear();
                        postEditorStore.finishEditing();
                        colibriEventBus.emit('post-editor:close');
                    } catch (error) { toastError(error.message); }
                    finally { state.postSubmitting = false; }
                    return;
                }

                if(state.postMediaUploadProgress || postEditorStore.videoUploadActive) {
                    toastError('Please wait until the video upload reaches 100%.');
                    return;
                }

                if(state.videoUploadFailed) {
                    toastError('Video upload failed. Remove the video and retry.');
                    return;
                }

                state.postSubmitting = true;

                const endpoint = postEditorStore.isEditingPost ? 'post/update' : 'create';
                const apiClient = postEditorStore.isEditingPost ? colibriAPI().userTimeline() : colibriAPI().postEditor();
                const submitData = postEditorStore.isEditingPost ? {
                    id: postData.value.id,
                    content: postData.value.content
                } : getFormSubmitData();

                await apiClient.with(submitData)[postEditorStore.isEditingPost ? 'putTo' : 'sendTo'](endpoint).then((response) => {
                    if(postEditorStore.isEditingPost) {
                        timelineStore.updatePost(response.data.data);
                        colibriEventBus.emit('timeline:post-updated', response.data.data);
                        toastSuccess(__t('toast.post.updated'));
                    }
                    else {
                        timelineStore.prependPost(response.data.data);
                    }

                    autoResize(postTextInputField.value);

                    postEditorStore.finishEditing();
                    clearLocalMediaPreviews();

                    colibriEventBus.emit('post-editor:close');
                }).catch((error) => {
                    toastError(error.response?.data?.message || error.message);

                    if(PostTypeUtils.isPoll(postData.value.type)) {
                        postEditorStore.validatePollOptions(error.response?.data?.errors || {});
                    }
                });

                state.postSubmitting = false;
            }

            const selectDocument = () => {
                postDocumentFileInput.value.click();
            }

            const selectImage = () => {
                publication.pick('image', postImageFileInput.value).catch(error => toastError(error.message));
            }

            const selectAudio = () => {
                postAudioFileInput.value.click();
            }

            const selectVideo = () => {
                publication.pick('video', postVideoFileInput.value).catch(error => toastError(error.message));
            }

            const createPoll = () => {
                colibriAPI().postEditor().sendTo('poll/create').then((response) => {
                    postEditorStore.fetchDraftPost({
                        preserveContent: true
                    });
                });
            };

            const selectGif = (gifItem) => {
                colibriAPI().postEditor().with({
                    id: gifItem.id
                }).sendTo('gif/create').then((response) => {
                    postEditorStore.fetchDraftPost({
                        preserveContent: true
                    });
                }).catch((error) => {
                    toastError(error.response.data.message);
                });

                state.gifMenu.close();
            };

            return {
                state: state,
                mainMenuAnchor: mainMenuAnchor,
                mainMenuPanel: mainMenuPanel,
                mainMenuPosition: mainMenuPosition,
                openMainMenu: openMainMenu,
                videoUploadActive: computed(() => postEditorStore.videoUploadActive),
                isLocalPublication: computed(() => publication.selections.value.length > 0),
                userData: userData,
                postData: postData,
                textInputHandler: textInputHandler,
                postTextInputField: postTextInputField,
                PostTypeUtils: PostTypeUtils,
                PostType: PostType,
                openCheatSheetPanel: openCheatSheetPanel,
                submitButtonStatus: submitButtonStatus,
                onImageSelect: async (event) => {
                    const files = Array.from(event.target.files || []);
                    event.target.value = '';
                    for(const file of files) await uploadPostMedia(file, 'image');
                },
                onAudioSelect: (event) => {
                    uploadPostMedia(event.target.files[0], 'audio');
                },
                onVideoSelect: (event) => {
                    uploadPostMedia(event.target.files[0], 'video');
                },
                onDocumentSelect: (event) => {
                    uploadPostMedia(event.target.files[0], 'document');
                },
                onAudioRecorded: (audioFile) => {
                    state.recorderMenu.close();

                    uploadPostMedia(audioFile, 'audio');
                },
                onMediaPaste: (event) => {
                    if(postEditorStore.isEditingPost) {
                        return false;
                    }

                    postEditorStore.preservedPostData = {
                        content: postData.value.content
                    };

                    imagePasteHandler(event, (imageFile) => {
                        uploadPostMedia(imageFile, 'image');
                    });
                },
                submitForm: submitForm,
                deletePostMedia: (mediaItem) => {
                    if (state.postSubmitting) return;
                    if (mediaItem.client_uid) { publication.remove(mediaItem); return; }
                    if(postEditorStore.isEditingPost || postEditorStore.videoUploadActive) {
                        return false;
                    }

                    if(mediaItem.is_local_preview && ! mediaItem.media_id) {
                        clearLocalMediaPreviews();
                        state.videoUploadFailed = false;
                        return;
                    }

                    mediaItem.deleted = true;

                    colibriAPI().postEditor().with({
                        id: mediaItem.media_id || mediaItem.id
                    }).delete('media/delete').then((response) => {
                        if(mediaItem.type === 'video') {
                            clearLocalMediaPreviews();
                            state.videoUploadFailed = false;
                        }
                        postEditorStore.fetchDraftPost({
                            preserveContent: true
                        });
                    }).catch((error) => {
                        mediaItem.deleted = false;
                        toastError(error.response?.data?.message || error.message);
                    });
                },
                deletePostLinkSnapshot: () => {
                    if(postEditorStore.isEditingPost) {
                        return false;
                    }

                    ignoredLinkSnapshots.value.push(postData.value.relations.link_snapshot.url);

                    colibriAPI().postEditor().delete('link/delete').then(() => {
                        postEditorStore.deleteLinkSnapshot();
                        state.isLinkPreviewing = false;
                    });
                },
                deletePostPoll: () => {
                    if(postEditorStore.isEditingPost) {
                        return false;
                    }

                    colibriAPI().postEditor().delete('poll/delete').then(() => {
                        postEditorStore.fetchDraftPost({
                            preserveContent: true
                        });
                    });
                },
                deletePostGif: () => {
                    postEditorStore.resetDraftPost();
                },
                postHasMedia: computed(() => {
                    return publication.selections.value.length || state.localMediaPreviews.length || postData.value.relations?.media?.length;
                }),
                postHasPoll: computed(() => {
                    return postData.value.relations?.poll;
                }),
                postHasLinkSnapshot: computed(() => {
                    if(postData.value.relations?.link_snapshot) {
                        return true;
                    }

                    return false;
                }),
                postHasQuotedPost: computed(() => {
                    return postEditorStore.quotedPost !== null;
                }),
                postMedia: postMedia,
                currentPostType: computed(() => {
                    if (publication.selections.value.length) return publication.selections.value[0].type;
                    if(state.localMediaPreviews.length) {
                        return state.localMediaPreviews[0].type;
                    }

                    return postData.value.type;
                }),
                quotedPost: computed(() => {
                    return postEditorStore.quotedPost;
                }),
                postLinkSnapshot: computed(() => {
                    return postData.value.relations.link_snapshot;
                }),
                selectGif: selectGif,
                createPoll: createPoll,
                selectImage: selectImage,
                selectVideo: selectVideo,
                selectAudio: selectAudio,
                selectDocument: selectDocument,
                postImageFileInput: postImageFileInput,
                postVideoFileInput: postVideoFileInput,
                postDocumentFileInput: postDocumentFileInput,
                postAudioFileInput: postAudioFileInput,
                postTextInputPlaceholder: computed(() => {
                    if(postEditorStore.isEditingPost) {
                        return __t('editor.edit_post_text_input_placeholder');
                    }

                    if(PostTypeUtils.isPoll(postData.value.type)) {
                        return __t('editor.post_poll_input_placeholder');
                    }
                    else{
                        return __t('editor.post_text_input_placeholder');
                    }
                }),
                postMediaButtonStatus: (postType = null) => {
                    if (publication.selecting.value || publication.selections.value.length) return publication.selecting.value || state.postSubmitting || postType !== 'image' || publication.selections.value[0].type !== 'image';
                    if (state.postSubmitting || postEditorStore.isEditingPost) {
                        return true;
                    }
                    else if(state.recorderMenu.status && PostTypeUtils.isRecording(postType)) {
                        return false;
                    }
                    else if(state.recorderMenu.status) {
                        return true;
                    }
                    else{
                        const editorPostType = state.localMediaPreviews.length ? state.localMediaPreviews[0].type : postData.value.type;

                        if(PostTypeUtils.isText(editorPostType)) {
                            return false;
                        }
                        else{
                            if (PostTypeUtils.isImage(editorPostType) && PostTypeUtils.isImage(postType)) {
                                return false;
                            }

                            return !!editorPostType;
                        }
                    }
                },
                insertPostEmoji: (emojiSymbol) => {
                    postData.value.content = insertSymbolAtCaret(postTextInputField.value, emojiSymbol);
                    postTextInputField.value.focus();
                },
                handleFileDrop: (event) => {
                    state.isDragging = false;

                    if(postEditorStore.isEditingPost) {
                        return false;
                    }

					const droppedFile = event.dataTransfer.files[0];

					if (droppedFile) {
						if (droppedFile.type.startsWith('image')) {
                            uploadPostMedia(droppedFile, 'image');
                        }
                        else if(droppedFile.type.startsWith('video')) {
                            uploadPostMedia(droppedFile, 'video');
                        }
					}
                },
                markPostAsSensitive: postEditorStore.markPostAsSensitive,
                markPostAsAiGenerated: postEditorStore.markPostAsAiGenerated,
                isSensitivePost: computed(() => {
                    return postEditorStore.isSensitive;
                }),
                isAiGeneratedPost: computed(() => {
                    return postEditorStore.isAiGenerated;
	                }),
                    isEditingPost: computed(() => {
                        return postEditorStore.isEditingPost;
                    }),
                    submitButtonText: computed(() => {
                        return postEditorStore.isEditingPost ? __t('labels.save_changes') : __t('editor.publish');
                    }),
	                selectMention: (username) => {
					let mentionMatch = matchMention(postTextInputField.value);

					if(mentionMatch) {
						postData.value.content = completeText(postTextInputField.value, {
							completable: `@${username}`,
							start: mentionMatch.start,
							end: mentionMatch.end
						});

						postTextInputField.value.focus();
					}
                }
            };
        },
        components: {
            PublicationAudience,
            PrimaryTextButton: PrimaryTextButton,
            MediaCreateButton: MediaCreateButton,
            DropdownButton: DropdownButton,
            DropdownMenu: DropdownMenu,
            AvatarSmall: AvatarSmall,
            DropdownMenuItem: DropdownMenuItem,
            MentionsPicker: MentionsPicker,
            RichMenu: RichMenu,
            RichMenuItem: RichMenuItem,
            EmojisPickerButton: EmojisPickerButton,
            MediaDeleteButton: defineAsyncComponent(() => {
                return import('@D/components/timeline/editor/buttons/MediaDeleteButton.vue');
            }),
            MediaBlurOverlay: defineAsyncComponent(() => {
                return import('@D/components/timeline/editor/animations/MediaBlurOverlay.vue');
            }),
            PostPollForm: defineAsyncComponent(() => {
                return import('@D/components/timeline/editor/poll/PostPollForm.vue');
            }),
            PostGifForm: defineAsyncComponent(() => {
                return import('@D/components/timeline/editor/gif/PostGifForm.vue');
            }),
            PostRecordingForm: defineAsyncComponent(() => {
                return import('@D/components/timeline/editor/recording/PostRecordingForm.vue');
            }),
            PostGifPreview: defineAsyncComponent(() => {
                return import('@D/components/timeline/editor/preview/gif/PostGifPreview.vue');
            }),
            PostDocumentPreview: defineAsyncComponent(() => {
                return import('@D/components/timeline/editor/preview/document/PostDocumentPreview.vue');
            }),
            PostVideoPreview: defineAsyncComponent(() => {
                return import('@D/components/timeline/editor/preview/video/PostVideoPreview.vue');
            }),
            SensitivePostTape: defineAsyncComponent(() => {
                return import('@D/components/timeline/editor/assets/SensitivePostTape.vue');
            }),
            MediaFileDropper: defineAsyncComponent(() => {
                return import('@D/components/timeline/editor/parts/MediaFileDropper.vue');
            }),
            EmojisPicker: defineAsyncComponent(() => {
                return import('@D/components/emojis/EmojisPicker.vue');
            }),
            PublicationQuote: defineAsyncComponent(() => {
                return import('@D/components/timeline/feed/parts/quote/PublicationQuote.vue');
            }),
            PostLinkSnapshotPreview: defineAsyncComponent(() => {
                return import('@D/components/timeline/editor/preview/link/PostLinkSnapshotPreview.vue');
            })
        }
    });
</script>
