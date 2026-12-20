<template>
	<div class="story-preview fixed inset-0 z-50 flex items-center justify-center bg-black text-white">
		<div class="story-preview__frame">
		<div class="absolute inset-x-0 top-0 z-30 flex items-center justify-between px-3 pb-5 from-black/75 to-transparent bg-gradient-to-b" style="padding-top: calc(var(--mobile-safe-top, 0px) + 0.75rem);">
			<button
				type="button"
				class="inline-flex size-11 items-center justify-center rounded-xl bg-black/35 text-white backdrop-blur-md"
				aria-label="Close story preview"
				v-on:click="leavePreview"
			>
				<SvgIcon name="chevron-left" type="line" classes="size-5"></SvgIcon>
			</button>
			<h1 class="min-w-0 truncate px-3 text-title-3 font-semibold">New story</h1>
			<div class="size-11"></div>
		</div>

		<div v-if="media" class="absolute inset-0 flex items-center justify-center overflow-hidden">
			<video
				v-if="isVideo"
				v-bind:src="media.preview_url || media.source_url"
				ref="previewVideo"
				class="size-full object-contain"
				autoplay
				loop
				v-bind:muted="! isSoundEnabled"
				playsinline
				webkit-playsinline
				preload="metadata"
				v-on:play="isPlaying = true"
				v-on:pause="handlePause"
			></video>
			<img
				v-else
				v-bind:src="media.preview_url || media.source_url"
				class="size-full object-contain"
				alt="Story preview"
			/>
		</div>
		<button
			v-if="isVideo"
			type="button"
			class="story-preview__playback group absolute inset-0 z-20 grid cursor-pointer place-items-center focus-visible:outline-none"
			v-bind:aria-label="isPlaying ? 'Pause video' : 'Play video'"
			v-on:click.stop="togglePlayback"
		>
			<span class="inline-flex size-14 items-center justify-center rounded-full bg-black/45 text-white shadow-lg group-hover:bg-black/65 group-focus-visible:ring-2 group-focus-visible:ring-white" aria-hidden="true">
				<SvgIcon v-bind:name="isPlaying ? 'pause' : 'play'" type="solid" classes="size-6"></SvgIcon>
			</span>
		</button>
		<div v-if="isVideo" class="story-preview__controls absolute right-4 z-30">
			<button
				type="button"
				class="inline-flex size-11 items-center justify-center rounded-full bg-black/55 text-white shadow-lg backdrop-blur-md"
				v-bind:aria-label="isSoundEnabled ? 'Mute story preview' : 'Enable story sound'"
				v-on:click="toggleSound"
			>
				<SvgIcon v-bind:name="isSoundEnabled ? 'volume-max' : 'volume-x'" type="line" classes="size-5"></SvgIcon>
			</button>
		</div>

		<div class="absolute inset-x-0 bottom-0 z-30 px-4 pt-20 from-black/85 via-black/45 to-transparent bg-gradient-to-t story-preview__actions" style="padding-bottom: calc(var(--mobile-safe-bottom, 0px) + 1rem);">
			<div v-if="selectedMusicTrack" class="mb-2 flex items-center justify-between gap-3 rounded-xl bg-black/65 px-3 py-2 text-par-s">
				<span class="min-w-0 truncate">{{ selectedMusicTrack.title }}</span>
				<button v-if="! musicIsBaked" type="button" class="shrink-0 underline" v-on:click="clearMusic">Remove</button>
			</div>
			<div v-if="musicError && isSoundEnabled" class="mb-3 flex items-center justify-between gap-3 rounded-2xl border border-white/15 bg-black/60 px-4 py-3 text-par-s text-white/90 backdrop-blur-md" role="status">
				<span>{{ musicError }}</span>
				<button type="button" class="shrink-0 font-semibold underline" v-on:click="retryMusic">Retry</button>
			</div>
			<div v-if="isPublishing || isUploading" class="mb-3 rounded-2xl border border-white/15 bg-black/45 px-4 py-3 text-center text-par-s text-white/85 backdrop-blur-md" role="status" aria-live="polite">
				{{ publishLabel }}
				<span v-if="uploadProgress"> {{ uploadProgress }}%</span>
			</div>
			<div v-if="uploadError && !isUploading" class="mb-3 flex items-center justify-between gap-3 rounded-2xl border border-red-300/30 bg-red-950/70 px-4 py-3 text-par-s text-white" role="alert">
				<span>{{ uploadError }}</span>
				<button type="button" class="shrink-0 font-semibold underline" v-on:click="retryUpload">Retry</button>
			</div>

			<div class="grid grid-cols-2 gap-3">
				<button
					type="button"
					class="min-h-12 rounded-2xl border border-white/25 bg-white/10 px-4 text-par-m font-semibold text-white backdrop-blur-md disabled:cursor-wait disabled:opacity-50"
					v-bind:disabled="! media || isPublishing || isUploading"
					v-on:click="showEditNotice"
				>
					Edit
				</button>
				<button
					type="button"
					class="min-h-12 rounded-2xl bg-white px-4 text-par-m font-semibold text-black disabled:cursor-wait disabled:opacity-50"
					v-bind:disabled="! media || isPublishing"
					v-on:click="publish"
				>
					{{ publishButtonLabel }}
				</button>
			</div>
		</div>

		</div>
		<dialog
			ref="editNotice"
			class="story-preview__edit-notice m-auto w-[calc(100%-2rem)] max-w-sm rounded-3xl border border-white/15 bg-[#171717] p-5 text-white shadow-2xl"
			aria-labelledby="story-edit-notice-title"
			aria-describedby="story-edit-notice-description"
		>
			<h2 id="story-edit-notice-title" class="text-par-l font-semibold">Coming soon</h2>
			<p id="story-edit-notice-description" class="mt-2 text-par-s leading-5 text-white/75">Story editing will be available soon. You can still publish your story.</p>
			<form method="dialog" class="mt-5">
				<button type="submit" autofocus class="min-h-11 w-full rounded-xl bg-white px-4 text-par-s font-semibold text-black">Got it</button>
			</form>
		</dialog>
	</div>
</template>

<script>
	import { computed, defineComponent, onBeforeUnmount, onMounted, ref, watch } from 'vue';
	import { useRouter } from 'vue-router';
	import { useStoriesEditorStore } from '@M/store/stories/editor.store.js';
	import { colibriAPI } from '@/kernel/services/api-client/native/index.js';

	export default defineComponent({
		setup: function() {
			const router = useRouter();
			const storiesEditorStore = useStoriesEditorStore();
			const editNotice = ref(null);
			const previewVideo = ref(null);
			const isPlaying = ref(false);
			const isSoundEnabled = ref(false);
			const isMusicLoading = ref(false);
			const musicError = ref('');
			let musicAudio = null;
			let musicRequestToken = 0;

			const media = computed(() => storiesEditorStore.previewMedia);
			const isVideo = computed(() => media.value?.type === 'video');
			const isUploading = computed(() => storiesEditorStore.isUploading);
			const isPublishing = computed(() => storiesEditorStore.isPublishing);
			const uploadProgress = computed(() => storiesEditorStore.uploadProgress);
			const uploadError = computed(() => storiesEditorStore.uploadError);
			const publishLabel = computed(() => {
				if(isPublishing.value && isUploading.value) return 'Publishing when upload finishes';
				if(isUploading.value) return 'Uploading media — you can publish now';
				return 'Publishing story';
			});
			const publishButtonLabel = computed(() => {
				if(isPublishing.value && isUploading.value) return 'Publishing after upload…';
				if(isPublishing.value) return 'Publishing…';
				return isUploading.value ? 'Publish after upload' : 'Publish story';
			});
			const selectedMusicTrack = computed(() => storiesEditorStore.selectedMusicTrack);
			const musicIsBaked = computed(() => Boolean(storiesEditorStore.creativeMusicBaked && selectedMusicTrack.value?.id));

			const stopMusic = () => {
				if(musicAudio) {
					musicAudio.pause();
					musicAudio.removeAttribute('src');
					musicAudio.load();
				}
			};

			const loadMusic = async () => {
				if(! musicAudio) return;
				const track = selectedMusicTrack.value;
				const token = ++musicRequestToken;
				musicError.value = '';
				isMusicLoading.value = false;
				stopMusic();

				if(! track?.id || musicIsBaked.value) return;

				isMusicLoading.value = true;
				try {
					const response = await colibriAPI().storyMusic().getFrom(`tracks/${track.id}/play-url`);
					const playUrl = response?.data?.data?.play_url;
					if(token !== musicRequestToken) return;
					if(! playUrl) throw new Error('Missing music URL');

					musicAudio.src = playUrl;
					musicAudio.load();
					playMusic();
				}
				catch (error) {
					if(token === musicRequestToken) musicError.value = 'Music could not be loaded.';
				}
				finally {
					if(token === musicRequestToken) isMusicLoading.value = false;
				}
			};

			const playMusic = async () => {
				const video = previewVideo.value;
				if(! musicAudio?.src || ! video || video.paused || ! isSoundEnabled.value) return;
				const token = musicRequestToken;
				try {
					await musicAudio.play();
					if(token === musicRequestToken) musicError.value = '';
				}
				catch (error) {
					if(token === musicRequestToken && error?.name !== 'AbortError') {
						musicError.value = 'Music could not be played.';
					}
				}
			};

			const togglePlayback = async () => {
				const video = previewVideo.value;
				if(! video) return;
				if(video.paused) {
					try {
						const playback = video.play();
						playMusic();
						await playback;
					}
					catch (error) { handlePause(); }
				}
				else {
					video.pause();
				}
			};

			const handlePause = () => {
				isPlaying.value = false;
				musicAudio?.pause();
			};

			const toggleSound = async () => {
				isSoundEnabled.value = ! isSoundEnabled.value;
				if(previewVideo.value) previewVideo.value.muted = ! isSoundEnabled.value;
				if(isSoundEnabled.value) {
					if(! musicIsBaked.value && selectedMusicTrack.value?.id && ! musicAudio?.src) {
						if(isMusicLoading.value) return;
						await loadMusic();
						return;
					}
					await playMusic();
				}
				else {
					musicAudio?.pause?.();
				}
			};
			const retryMusic = () => {
				if(musicAudio?.src && ! musicAudio.error) return playMusic();
				return loadMusic();
			};

			const clearMusic = () => storiesEditorStore.clearSelectedMusicTrack();

			onMounted(() => {
				musicAudio = new Audio();
				musicAudio.loop = true;
				musicAudio.preload = 'auto';
				musicAudio.addEventListener('error', () => {
					if(musicAudio?.src) musicError.value = 'Music could not be played.';
				});
				loadMusic();
			});

			watch(() => [selectedMusicTrack.value?.id, musicIsBaked.value], () => loadMusic());

			onBeforeUnmount(() => {
				musicRequestToken++;
				stopMusic();
				musicAudio = null;
			});

			const showEditNotice = () => editNotice.value?.showModal();

			const publish = async () => {
				try {
					const result = await storiesEditorStore.publishStory({
						musicBaked: storiesEditorStore.creativeMusicBaked
					});

					toastSuccess(result?.queued ? 'Story upload started' : __t('toast.story.story_published'));
					storiesEditorStore.resetEditor();
					router.push({ name: 'home_index' });
				}
				catch(error) {
					toastError(error?.message || 'Story could not be published.');
				}
			};

			const retryUpload = async () => {
				try {
					await storiesEditorStore.retryUpload();
				}
				catch(error) {
					toastError(error?.message || 'Story upload failed.');
				}
			};

			const leavePreview = async () => {
				if(isPublishing.value || isUploading.value) return;

				try {
					await storiesEditorStore.deleteMedia();
					storiesEditorStore.resetEditor();
					router.push({ name: 'home_index' });
				} catch(error) {
					toastError(error.message);
				}
			};

			return {
				media,
				isVideo,
				previewVideo,
				isPlaying,
				isSoundEnabled,
				selectedMusicTrack,
				musicIsBaked,
				musicError,
				isUploading,
				isPublishing,
				uploadProgress,
				uploadError,
				publishLabel,
				publishButtonLabel,
				editNotice,
				retryMusic,
				retryUpload,
				clearMusic,
				togglePlayback,
				handlePause,
				toggleSound,
				showEditNotice,
				publish,
				leavePreview,
			};
		}
	});
</script>

<style scoped>
.story-preview__frame {
	position: absolute;
	inset: 0;
	overflow: hidden;
	background: #000;
}
.story-preview__controls {
	top: calc(var(--mobile-safe-top, 0px) + 4.5rem);
}
.story-preview__edit-notice::backdrop {
	background: rgb(0 0 0 / 55%);
}

@media (min-width: 768px) {
	.story-preview__frame {
		position: relative;
		inset: auto;
		flex: none;
		width: min(420px, calc((100dvh - 32px) * 0.5625));
		aspect-ratio: 9 / 16;
		border: 1px solid rgba(255, 255, 255, 0.16);
		border-radius: 24px;
		box-shadow: 0 24px 80px rgba(0, 0, 0, 0.48);
	}

	.story-preview__frame > .story-preview__actions {
		padding-bottom: 1rem !important;
	}
}
</style>
