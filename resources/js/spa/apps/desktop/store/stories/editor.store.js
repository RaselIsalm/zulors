import { defineStore } from 'pinia';
import { publicationManager } from '@/kernel/services/media/publications/index.js';
import { publicationMediaType } from '@/kernel/services/media/publications/selection.js';
import { directVideoUpload } from '@/kernel/services/media/r2-direct-video-upload.js';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
import { useStoriesStore } from '@D/store/stories/stories.store.js';
import { appendStoryMusicUploadMetadata, storyMusicPublishPayload, storyMusicUploadOptions } from '@/kernel/services/media/story-music-upload.js';

const useStoriesEditorStore = defineStore('stories_editor_store', {
	state: function() {
		return {
			opened: false,
			isUploading: false,
			uploadError: null,
			uploadProgress: 0,
			storyMedia: null,
			publicationSelection: null,
			publicationOptions: {},
			storyMediaObjectUrl: null,
			selectedMusicTrack: null,
			storyData: {
				content: ''
			}
		}
	},
	getters: {
		isOpen: (state) => {
            return state.opened;
        },
		isFormValid: (state) => {
			return Boolean(state.storyMedia?.upload_complete) && !state.isUploading;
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
		openEditor: function() {
			this.opened = true;
		},
		closeEditor: function() {
			this.opened = false;
		},
		resetEditor: function() {
			this.publicationSelection = null;
			this.publicationOptions = {};
			this.releaseMediaPreview();
			this.uploadProgress = 0;
			this.uploadError = null;
			this.storyMedia = null;
			this.selectedMusicTrack = null;
			this.storyData = {
				content: ''
			}
		},
		setSelectedMusicTrack: function(trackData) {
			this.selectedMusicTrack = trackData;
		},
		clearSelectedMusicTrack: function() {
			this.selectedMusicTrack = null;
		},
		publishStory: async function() {
			if (this.publicationSelection) {
				await publicationManager.enqueue({ kind: 'story', content: this.storyData.content, privacy: this.storyData.privacy || 'all', selected_user_ids: this.storyData.selected_user_ids || [], ...this.publicationOptions, ...storyMusicPublishPayload(this.selectedMusicTrack) }, [this.publicationSelection]);
				return { queued: true };
			}
			const state = this;
			const storiesStore = useStoriesStore();
			if (state.storyMedia) {
				await colibriAPI().storyEditor().with({
					content: state.storyData.content,
					...storyMusicPublishPayload(state.selectedMusicTrack)
				}).withTimeout(90000).sendTo('create').then((response) => {
					if(response.data.data) {
						storiesStore.prependFeedItem(response.data.data);
					}
				}).catch((error) => {
					if(error.response) {
						throw new Error(error.response.data.message);
					}
					throw error;
				});
			}
		},
		uploadMedia: async function(mediaFile, options = {}) {
			const mediaOptions = { ...options };
			delete mediaOptions.skip_publication_manager;
			const uploadOptions = storyMusicUploadOptions(mediaFile, mediaOptions);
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
			if(publicationMediaType(mediaFile) === 'video' || mediaFile.type?.startsWith('video/')) {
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
							this.storyMedia = { ...upload, upload_created: true, upload_complete: false, source_url: this.storyMediaObjectUrl, preview_url: this.storyMediaObjectUrl };
						},
					});
					if(media) {
						this.storyMediaObjectUrl = this.storyMediaObjectUrl || URL.createObjectURL(mediaFile);
						this.storyMedia = { ...media, upload_created: true, upload_complete: true, source_url: this.storyMediaObjectUrl, preview_url: this.storyMediaObjectUrl };
						if(this.discardUploadedMedia) {
							this.discardUploadedMedia = false;
							await this.deleteMedia();
						}
						return;
					}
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
			if(publicationMediaType(mediaFile) === 'image' || mediaFile.type?.startsWith('image/')) {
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
					if(!media) throw new Error('The story image upload returned no media.');
					this.storyMediaObjectUrl = this.storyMediaObjectUrl || URL.createObjectURL(mediaFile);
					this.storyMedia = { ...media, upload_created: true, upload_complete: true, source_url: media.source_url || this.storyMediaObjectUrl, preview_url: media.preview_url || media.source_url || this.storyMediaObjectUrl };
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
		retryUpload: async function(file, options = {}) {
			if(!file) throw new Error('Select the media again to retry this upload.');
			return this.uploadMedia(file, { ...options, skip_publication_manager: true });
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
