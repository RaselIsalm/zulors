import { defineStore } from 'pinia';
import { publicationManager } from '@/kernel/services/media/publications/index.js';
import { publicationMediaType, releasePublicationSelection } from '@/kernel/services/media/publications/selection.js';
import { directVideoUpload } from '@/kernel/services/media/r2-direct-video-upload.js';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
import { useStoriesStore } from '@M/store/stories/stories.store.js';
import { appendStoryMusicUploadMetadata, storyMusicPublishPayload, storyMusicUploadOptions } from '@/kernel/services/media/story-music-upload.js';
import { clearStoryEditorDraft, loadStoryEditorDraft, saveStoryEditorDraft } from '@/kernel/services/media/story-editor-draft.js';

const STORY_EDITOR_PROVIDER = String(import.meta.env.VITE_STORY_EDITOR_PROVIDER || 'legacy').toLowerCase();
const STORY_EDITOR_LEGACY_FALLBACK = String(import.meta.env.VITE_STORY_EDITOR_LEGACY_FALLBACK ?? 'true') !== 'false';
const IMGLY_CESDK_LICENSE = String(import.meta.env.VITE_IMGLY_CESDK_LICENSE_KEY || import.meta.env.VITE_IMGLY_LICENSE_KEY || '').trim();
const activeStoryUploads = new WeakMap();

function isLocalEditableMedia(file) {
	const mime = file?.type || file?.mime || '';

	return file instanceof Blob && ! file.native_file_id
		&& (publicationMediaType(file) === 'image' || publicationMediaType(file) === 'video' || mime.startsWith('image/') || mime.startsWith('video/'))
		&& ! /\.gif$/i.test(file?.name || '');
}

function storyClipOptionsFromCandidate(clipCandidate = null) {
	if(! clipCandidate) {
		return {};
	}

	return {
		clip_start_seconds: Math.max(0, Math.floor(Number(clipCandidate.clipStartSeconds || 0))),
		clip_duration_seconds: Math.max(1, Math.min(60, Math.ceil(Number(clipCandidate.clipDurationSeconds || 60))))
	};
}

const useStoriesEditorStore = defineStore('mobile_stories_editor_store', {
	state: function() {
		return {
			discardUploadedMedia: false,
			isUploading: false,
			uploadError: null,
			uploadProgress: 0,
			videoClipCandidate: null,
			storyMedia: null,
			storyImageTransform: { scale: 1, translateX: 0, translateY: 0, rotation: 0 },
			publicationSelection: null,
			publicationOptions: {},
			storyMediaObjectUrl: null,
			creativeDraft: null,
			creativeEditorOpen: false,
			creativeEditorDirty: false,
			creativeEditorInitialMusicTrack: null,
			creativeEditorInitialMusicBaked: false,
			creativeMusicBaked: false,
			isPublishing: false,
			selectedMusicTrack: null,
			storyData: {
				content: ''
			}
		}
	},
	getters: {
		isFormValid: (state) => {
			return Boolean(state.storyMedia?.upload_complete || (state.creativeDraft?.file && !state.storyMedia))
				&& !state.isUploading && !state.isPublishing;
		},
		previewMedia: (state) => {
			if(state.storyMedia) return state.storyMedia;

			if(state.creativeDraft?.file && state.creativeDraft?.objectUrl) {
				return {
					type: state.creativeDraft.type,
					source_url: state.creativeDraft.objectUrl,
					preview_url: state.creativeDraft.objectUrl,
					mime: state.creativeDraft.mime,
					name: state.creativeDraft.name,
					is_local_preview: true,
				};
			}

			return null;
		},
		hasCreativeDraft: (state) => {
			return Boolean(state.creativeDraft?.file && state.creativeDraft?.objectUrl);
		},
		creativeEditorEnabled: () => {
			return STORY_EDITOR_PROVIDER === 'imgly' && Boolean(IMGLY_CESDK_LICENSE);
		},
		imglyLicenseKey: () => {
			return IMGLY_CESDK_LICENSE;
		},
		legacyEditorFallbackEnabled: () => {
			return STORY_EDITOR_LEGACY_FALLBACK;
		}
	},
	actions: {
		releaseMediaPreview: function() {
			if(this.storyMediaObjectUrl) URL.revokeObjectURL(this.storyMediaObjectUrl);
			this.storyMediaObjectUrl = null;
		},
		setLocalMediaPreview: function(file) {
			if(!file || !(file instanceof Blob)) return;
			if(this.storyMediaObjectUrl) URL.revokeObjectURL(this.storyMediaObjectUrl);
			this.storyMediaObjectUrl = URL.createObjectURL(file);
			this.uploadError = null;
			this.storyMedia = {
				type: publicationMediaType(file) === 'video' ? 'video' : 'image',
				mime: file.type || 'application/octet-stream',
				name: file.name || 'story-media',
				source_url: this.storyMediaObjectUrl,
				preview_url: this.storyMediaObjectUrl,
				is_local_preview: true,
				upload_complete: false,
				upload_created: false,
			};
		},
		releaseCreativeDraft: function() {
			new Set([
				this.creativeDraft?.objectUrl,
				this.creativeDraft?.sourceObjectUrl,
			]).forEach((url) => {
				if(url) URL.revokeObjectURL(url);
			});

			this.creativeDraft = null;
		},
		persistCreativeDraft: function() {
			if(! this.creativeDraft?.file) return;

			saveStoryEditorDraft({
				...this.creativeDraft,
				selectedMusicTrack: this.selectedMusicTrack ? { ...this.selectedMusicTrack } : null,
				musicBaked: this.creativeMusicBaked,
			});
		},
		restoreCreativeDraft: async function() {
			if(this.creativeDraft || this.storyMedia) return false;

			const draft = await loadStoryEditorDraft();
			if(! draft?.blob) return false;

			const file = new File([draft.blob], draft.name || 'story-media', {
				type: draft.mime || draft.blob.type || 'application/octet-stream',
				lastModified: Date.now(),
			});
			const objectUrl = URL.createObjectURL(file);

			this.creativeDraft = {
				file,
				objectUrl,
				sourceObjectUrl: objectUrl,
				name: draft.name || file.name,
				mime: draft.mime || file.type,
				type: draft.type || (file.type?.startsWith('video/') ? 'video' : 'image'),
				clipCandidate: draft.clipCandidate || null,
				legacyUploadOptions: draft.legacyUploadOptions || {},
				uploadRequestId: draft.uploadRequestId || crypto.randomUUID(),
				exportMetadata: draft.exportMetadata || {},
				scene: draft.scene || null,
				edited: Boolean(draft.edited),
				createdAt: draft.updatedAt || Date.now(),
			};
			this.selectedMusicTrack = draft.selectedMusicTrack || null;
			this.creativeMusicBaked = Boolean(draft.musicBaked);
			this.creativeEditorOpen = false;

			return true;
		},
		resetEditor: function() {
			this.publicationSelection = null;
			this.publicationOptions = {};
			this.releaseMediaPreview();
			this.releaseCreativeDraft();
			this.creativeEditorOpen = false;
			this.creativeEditorDirty = false;
			this.creativeEditorInitialMusicTrack = null;
			this.creativeEditorInitialMusicBaked = false;
			this.clearVideoClipCandidate();
			this.creativeMusicBaked = false;
			this.discardUploadedMedia = false;
			this.isUploading = false;
			this.uploadError = null;
			this.isPublishing = false;
			this.uploadProgress = 0;
			this.storyMedia = null;
			this.storyImageTransform = { scale: 1, translateX: 0, translateY: 0, rotation: 0 };
			this.selectedMusicTrack = null;
			this.storyData = {
				content: ''
			}
			clearStoryEditorDraft();
		},
		setSelectedMusicTrack: function(trackData) {
			this.selectedMusicTrack = trackData;
			if(this.creativeEditorOpen) this.creativeEditorDirty = true;
			this.persistCreativeDraft();
		},
		clearSelectedMusicTrack: function() {
			this.selectedMusicTrack = null;
			if(this.creativeEditorOpen) this.creativeEditorDirty = true;
			this.persistCreativeDraft();
		},
		setVideoClipCandidate: function(clipCandidate) {
			this.clearVideoClipCandidate();
			this.videoClipCandidate = clipCandidate;
		},
		clearVideoClipCandidate: function() {
			if(this.videoClipCandidate?.objectUrl) {
				URL.revokeObjectURL(this.videoClipCandidate.objectUrl);
			}

			this.videoClipCandidate = null;
		},
		cancelPendingUpload: function() {
			if(this.isUploading) {
				this.discardUploadedMedia = true;
				return;
			}

			this.resetEditor();
		},
		canUseCreativeEditorForFile: function(file) {
			return this.creativeEditorEnabled && isLocalEditableMedia(file);
		},
		startCreativeDraft: function(file, clipCandidate = null) {
			if(! isLocalEditableMedia(file)) {
				return false;
			}

			this.publicationSelection = null;
			this.publicationOptions = {};
			this.releaseMediaPreview();
			this.releaseCreativeDraft();
			this.clearVideoClipCandidate();
			this.discardUploadedMedia = false;
			this.isUploading = false;
			this.uploadProgress = 0;
			this.storyMedia = null;
			this.creativeEditorOpen = false;
			this.creativeEditorDirty = false;
			this.creativeEditorInitialMusicTrack = null;
			this.creativeEditorInitialMusicBaked = false;
			this.creativeMusicBaked = false;
			this.selectedMusicTrack = null;
			this.storyData = {
				content: ''
			};

			this.creativeDraft = {
				file: file,
				objectUrl: URL.createObjectURL(file),
				name: file.name || (file.type?.startsWith('video/') ? 'story-video.mp4' : 'story-image.jpg'),
				mime: file.type || 'application/octet-stream',
				type: file.type?.startsWith('video/') ? 'video' : 'image',
				clipCandidate: clipCandidate,
				legacyUploadOptions: storyClipOptionsFromCandidate(clipCandidate),
				uploadRequestId: crypto.randomUUID(),
				createdAt: Date.now()
			};
			this.creativeDraft.sourceObjectUrl = this.creativeDraft.objectUrl;
			this.persistCreativeDraft();

			return true;
		},
		openCreativeEditor: function() {
			if(! this.creativeEditorEnabled || ! this.hasCreativeDraft) return false;

			this.creativeEditorInitialMusicTrack = this.selectedMusicTrack;
			this.creativeEditorInitialMusicBaked = this.creativeMusicBaked;
			this.creativeEditorDirty = false;
			this.creativeEditorOpen = true;

			return true;
		},
		closeCreativeEditor: function() {
			this.creativeEditorOpen = false;
			this.creativeEditorDirty = false;
			this.creativeEditorInitialMusicTrack = null;
			this.creativeEditorInitialMusicBaked = false;
		},
		discardCreativeChanges: function() {
			this.selectedMusicTrack = this.creativeEditorInitialMusicTrack || null;
			this.creativeMusicBaked = this.creativeEditorInitialMusicBaked;
			this.closeCreativeEditor();
			this.persistCreativeDraft();
		},
		applyCreativeExport: function(mediaFile, exportMetadata = {}, scene = null) {
			if(! this.creativeDraft?.file || ! mediaFile) {
				throw new Error('The story draft is no longer available.');
			}

			const previousObjectUrl = this.creativeDraft.objectUrl;
			const objectUrl = URL.createObjectURL(mediaFile);

			this.creativeDraft.file = mediaFile;
			this.creativeDraft.uploadRequestId = crypto.randomUUID();
			this.creativeDraft.objectUrl = objectUrl;
			this.creativeDraft.mime = mediaFile.type || this.creativeDraft.mime;
			this.creativeDraft.name = mediaFile.name || this.creativeDraft.name;
			this.creativeDraft.exportMetadata = { ...exportMetadata };
			this.creativeDraft.scene = scene || this.creativeDraft.scene || null;
			this.creativeDraft.edited = true;

			if(previousObjectUrl && previousObjectUrl !== this.creativeDraft.sourceObjectUrl) {
				URL.revokeObjectURL(previousObjectUrl);
			}

			this.closeCreativeEditor();
			this.persistCreativeDraft();
		},
		uploadCreativeDraftWithLegacy: async function() {
			const draft = this.creativeDraft;

			if(! draft?.file) {
				throw new Error('Select a photo or video.');
			}

			this.releaseCreativeDraft();

			return this.uploadMedia(draft.file, draft.legacyUploadOptions || {});
		},
		uploadCreativeExport: async function(mediaFile, exportMetadata = {}) {
			const uploadOptions = {
				...exportMetadata,
				skip_publication_manager: true
			};

			return this.uploadMedia(mediaFile, uploadOptions);
		},
		setCreativeMusicBaked: function(value) {
			this.creativeMusicBaked = Boolean(value);
			this.persistCreativeDraft();
		},
		publishStory: async function(options = {}) {
			if(this.isPublishing) return;

			this.isPublishing = true;

			try {
				// Upload starts when media is selected. A Publish tap during a large
				// transfer joins that transfer and publishes once it completes.
				const activeUpload = activeStoryUploads.get(this);
				if(activeUpload) await activeUpload;
				if(this.isUploading) throw new Error('Story media is still uploading. Please try again shortly.');

				if(this.creativeDraft?.file && (!this.storyMedia?.upload_complete || this.creativeDraft.edited)) {
					const selectedMusicTrack = this.selectedMusicTrack;
					if(this.storyMedia?.upload_created) await this.deleteMedia();
					this.selectedMusicTrack = selectedMusicTrack;
					await this.uploadMedia(this.creativeDraft.file, {
						...(this.creativeDraft.legacyUploadOptions || {}),
						...(this.creativeDraft.exportMetadata || {}),
						skip_publication_manager: true,
					});
				}

				const musicPayload = storyMusicPublishPayload(this.selectedMusicTrack, {
					bakedIntoMedia: (! this.creativeDraft || this.creativeDraft.edited)
						&& Boolean(options.musicBaked || this.creativeMusicBaked)
				});

				if (this.publicationSelection) {
					await publicationManager.enqueue({ kind: 'story', content: this.storyData.content || '', privacy: this.storyData.privacy || 'all', selected_user_ids: this.storyData.selected_user_ids || [], ...this.publicationOptions, ...musicPayload }, [this.publicationSelection]);
					return { queued: true };
				}

				const storiesStore = useStoriesStore();
				if (this.storyMedia) {
					await colibriAPI().storyEditor().with({
						content: this.storyData.content || '',
						story_image_transform: this.storyMedia.type === 'image' ? this.storyImageTransform : undefined,
						...musicPayload
					}).withTimeout(90000).sendTo('create').then((response) => {
						if(response.data.data) {
							storiesStore.prependFeedItem(response.data.data);
						}
					}).catch((error) => {
						if(error.response) {
							const status = error.response.status ? ` (HTTP ${error.response.status})` : '';
							throw new Error(`Story publish failed${status}: ${error.response.data?.message || 'server error'}`);
						}
						throw error;
					});
				}
			}
			finally {
				this.isPublishing = false;
			}
		},
		uploadMedia: function(mediaFile, options = {}) {
			const upload = this.performMediaUpload(mediaFile, options);
			activeStoryUploads.set(this, upload);

			return upload.finally(() => {
				if(activeStoryUploads.get(this) === upload) activeStoryUploads.delete(this);
			});
		},
		performMediaUpload: async function(mediaFile, options = {}) {
			const mediaOptions = { ...options };
			delete mediaOptions.skip_publication_manager;
			const uploadOptions = storyMusicUploadOptions(mediaFile, mediaOptions);
			if(this.creativeDraft?.file === mediaFile) {
				if(!this.creativeDraft.uploadRequestId) {
					this.creativeDraft.uploadRequestId = crypto.randomUUID();
					this.persistCreativeDraft();
				}
				uploadOptions.upload_request_id = this.creativeDraft.uploadRequestId;
			}
			this.uploadError = null;
			if(this.storyMedia?.upload_created && !this.storyMedia?.upload_complete) {
				try {
					await colibriAPI().storyEditor().delete('media/delete');
					this.storyMedia.upload_created = false;
				} catch(error) {
					this.uploadError = error.response?.data?.message || error.message || 'Unable to restart the story upload.';
					throw error;
				}
			}
			if(mediaFile instanceof Blob && !this.storyMedia?.upload_complete) this.setLocalMediaPreview(mediaFile);
			if(publicationMediaType(mediaFile) === 'video' || mediaFile?.type?.startsWith('video/')) {
				this.isUploading = true;
				let uploadCreated = false;
				try {
					const media = await directVideoUpload({
						file: mediaFile,
						options: uploadOptions,
						includePoster: true,
						retryCompletion: true,
						request: (action, payload) => colibriAPI().storyEditor().with(payload)
							.withTimeout(action === 'create' || action === 'complete' ? 90000 : 30000)
							.sendTo('media/video/direct/' + action),
						onProgress: progress => { this.uploadProgress = progress; },
						onCreated: upload => {
							uploadCreated = true;
							this.storyMediaObjectUrl = this.storyMediaObjectUrl || URL.createObjectURL(mediaFile);
							this.storyMedia = {
								...upload,
								upload_created: true,
								upload_complete: false,
								source_url: this.storyMediaObjectUrl,
								preview_url: this.storyMediaObjectUrl,
								is_local_preview: true,
							};
						},
					});
					if(media) {
						this.storyMediaObjectUrl = this.storyMediaObjectUrl || URL.createObjectURL(mediaFile);
						this.storyMedia = {
							...media,
							upload_created: true,
							upload_complete: true,
							source_url: this.storyMediaObjectUrl,
							preview_url: this.storyMediaObjectUrl,
							is_local_preview: true,
						};
						if(this.discardUploadedMedia) {
							this.discardUploadedMedia = false;
							await this.deleteMedia();
						}
						return;
					}
					throw new Error('Direct video upload is unavailable. Please try again when storage upload is available.');
				}
				catch(error) {
					if(uploadCreated) {
						const previewUrl = this.storyMediaObjectUrl || URL.createObjectURL(mediaFile);
						this.storyMediaObjectUrl = previewUrl;
						this.storyMedia = {
							...this.storyMedia,
							source_url: previewUrl,
							preview_url: previewUrl,
							is_local_preview: true,
							upload_created: true,
							upload_complete: false,
						};
					} else {
						this.setLocalMediaPreview(mediaFile);
					}
					this.uploadError = error.message || 'Story video upload failed.';
					throw error;
				}
				finally {
					this.isUploading = false;
					this.uploadProgress = 0;
				}
			}
			if(mediaFile.type.startsWith('image/')) {
				this.isUploading = true;

				try {
					const formData = new FormData();
					formData.append('media_file', mediaFile, mediaFile.name || `zulors-story-${Date.now()}.jpg`);
					appendStoryMusicUploadMetadata(formData, uploadOptions);

					const response = await colibriAPI().storyEditor()
						.with(formData)
						.withHeaders({ 'Content-Type': 'multipart/form-data' })
						.uploadProgress((event) => {
							const total = Number(event?.total || mediaFile.size || 1);
							this.uploadProgress = Math.min(100, Math.round((Number(event?.loaded || 0) / total) * 100));
						})
						.withTimeout(120000)
						.sendTo('media/upload');

					const media = response.data?.data;
					if(! media) throw new Error('The story image upload returned no media.');

					this.storyMediaObjectUrl = this.storyMediaObjectUrl || URL.createObjectURL(mediaFile);
					this.storyMedia = {
						...media,
						upload_created: true,
						upload_complete: true,
						source_url: this.storyMediaObjectUrl,
						preview_url: this.storyMediaObjectUrl,
						is_local_preview: true,
					};

					return media;
				}
				catch(error) {
					const previewUrl = this.storyMediaObjectUrl || URL.createObjectURL(mediaFile);
					this.storyMediaObjectUrl = previewUrl;
					this.storyMedia = {
						...this.storyMedia,
						type: 'image',
						mime: mediaFile.type || 'application/octet-stream',
						name: mediaFile.name || 'story-media',
						source_url: previewUrl,
						preview_url: previewUrl,
						is_local_preview: true,
						upload_created: true,
						upload_complete: false,
					};
					this.uploadError = error.response?.data?.message || error.message || 'Story image upload failed.';
					if(error.response) throw new Error(error.response.data.message || 'Story image upload failed.');
					throw error;
				}
				finally {
					this.isUploading = false;
					this.uploadProgress = 0;
				}
			}
			throw new Error('This story attachment type is unsupported. Choose a photo or video for direct R2 upload.');
		},
		retryUpload: async function() {
			if(!this.creativeDraft?.file) throw new Error('Select the media again to retry this upload.');
			return this.uploadMedia(this.creativeDraft.file, {
				...(this.creativeDraft.legacyUploadOptions || {}),
				...(this.creativeDraft.exportMetadata || {}),
				skip_publication_manager: true,
			});
		},
		deleteMedia: async function() {
			if (this.publicationSelection) {
				this.releaseMediaPreview();
				this.publicationSelection = null;
				this.publicationOptions = {};
				this.storyMedia = null;
				this.clearSelectedMusicTrack();
				return;
			}
			const shouldDeleteServerMedia = Boolean(this.storyMedia?.upload_created);
			if(shouldDeleteServerMedia) {
				await colibriAPI().storyEditor().delete('media/delete').catch((error) => {
					if(error.response) throw new Error(error.response.data.message || 'Unable to remove the story media.');
					throw error;
				});
			}

			this.releaseMediaPreview();
			this.storyMedia = null;
			this.clearSelectedMusicTrack();
		}
	}
});

export { useStoriesEditorStore };
