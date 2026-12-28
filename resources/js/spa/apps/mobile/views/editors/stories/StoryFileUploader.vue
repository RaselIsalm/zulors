<template>
	<div v-if="uploadProgress">
		<div class="flex">
			<div class="flex-1 bg-fill-tr h-1">
				<div class="bg-green-900 min-w-10 h-full" v-bind:style="{ width: uploadProgress + '%' }"></div>
			</div>
		</div>
	</div>
	<div class="hidden">
		<input v-on:change="handleMediaSelect" type="file" accept="image/*, video/*" ref="stroyMediaFileInput">
	</div>
</template>

<script>
	import { defineComponent, ref, computed, onMounted, onUnmounted } from 'vue';
	import { useRouter } from 'vue-router';
	import { colibriEventBus } from '@/kernel/events/bus/index.js';
	import { getStoryVideoClipCandidate, storyClipUploadOptions } from '@/kernel/services/media/story-video-clip.js';
	import { materializeNativePreviewFile, materializePublicationFile, publicationMediaType } from '@/kernel/services/media/publications/selection.js';
	import { publicationManager } from '@/kernel/services/media/publications/index.js';

	import { useStoriesEditorStore } from '@M/store/stories/editor.store.js';

	export default defineComponent({
		setup: function() {
			const router = useRouter();
			const storiesEditorStore = useStoriesEditorStore();
			const stroyMediaFileInput = ref(null);

			const handleMediaUpload = async (file) => {
				if(! file) {
					return;
				}

				try {
					if(storiesEditorStore.isUploading) {
						throw new Error('Wait for the current story upload to finish before choosing another file.');
					}
					const selectedMusicTrack = storiesEditorStore.selectedMusicTrack;
					if(storiesEditorStore.storyMedia?.upload_created) {
						await storiesEditorStore.deleteMedia();
					}
					const clipCandidate = await getStoryVideoClipCandidate(file);
					if(file instanceof Blob && ['image', 'video'].includes(publicationMediaType(file))) {
						storiesEditorStore.startCreativeDraft(file, clipCandidate);
					}
					if(selectedMusicTrack) storiesEditorStore.setSelectedMusicTrack(selectedMusicTrack);
					storiesEditorStore.setLocalMediaPreview(file);

					router.push({ name: 'story_editor' });
					storiesEditorStore.uploadMedia(file, {
						...storyClipUploadOptions(clipCandidate),
						skip_publication_manager: true,
					}).catch((error) => {
						if(! storiesEditorStore.isPublishing) toastError(error.message);
					});
				} catch (e) {
					toastError(e.message);

					if(router.currentRoute.value.name === 'story_editor' && ! storiesEditorStore.storyMedia && ! storiesEditorStore.isUploading) {
						router.replace({
							name: 'home_index'
						});
					}
				}
			}

			const selectStoryMedia = async () => {
				if(window.ZulorsUploadBridge?.postMessage) {
					try {
						const files = await publicationManager.pick('story', 'media');
						if(files !== null) {
							if(files.length) await handleMediaUpload(await materializeNativePreviewFile(files[0]));
							return;
						}
					} catch(error) {
						toastError(error.message);
						return;
					}
				}
				stroyMediaFileInput.value?.click();
			}

			onMounted(() => {
				colibriEventBus.on('story:create', selectStoryMedia);
			});

			onUnmounted(() => {
				colibriEventBus.off('story:create', selectStoryMedia);
			});

			return {
				stroyMediaFileInput: stroyMediaFileInput,
				
				uploadProgress: computed(() => {
					return storiesEditorStore.uploadProgress;
				}),
				handleMediaUpload: handleMediaUpload,
				handleMediaSelect: async (event) => {
						try {
							const file = event.target.files[0];
							await handleMediaUpload(window.ZulorsUploadBridge?.postMessage ? await materializePublicationFile(file) : file);
						} catch(error) {
							toastError(error.message);
						} finally {
							event.target.value = '';
						}
				},
			};
		}
	});
</script>
