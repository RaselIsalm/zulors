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
		<div v-if="isVideo" class="story-preview__controls absolute right-4 z-30 flex items-center gap-2">
			<button
				v-if="! musicIsBaked"
				type="button"
				class="inline-flex size-11 items-center justify-center rounded-full bg-black/55 text-white shadow-lg backdrop-blur-md"
				aria-label="Choose story music"
				v-on:click="showMusicPicker = true"
			>
				<SvgIcon name="music-note-01" type="line" classes="size-5"></SvgIcon>
			</button>
			<button
				type="button"
				class="inline-flex size-11 items-center justify-center rounded-full bg-black/55 text-white shadow-lg backdrop-blur-md"
				v-bind:aria-label="isPlaying ? 'Pause video' : 'Play video'"
				v-on:click="togglePlayback"
			>
				<SvgIcon v-bind:name="isPlaying ? 'pause' : 'play'" type="solid" classes="size-5"></SvgIcon>
			</button>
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
			<div v-if="isPublishing || isUploading" class="mb-3 rounded-2xl border border-white/15 bg-black/45 px-4 py-3 text-center text-par-s text-white/85 backdrop-blur-md">
				{{ publishLabel }}
				<span v-if="uploadProgress"> {{ uploadProgress }}%</span>
			</div>

			<div class="grid grid-cols-2 gap-3">
				<button
					type="button"
					class="min-h-12 rounded-2xl border border-white/25 bg-white/10 px-4 text-par-m font-semibold text-white backdrop-blur-md disabled:cursor-wait disabled:opacity-50"
					v-bind:disabled="! media || isPublishing || isUploading"
					v-on:click="openEditor"
				>
					Edit
				</button>
				<button
					type="button"
					class="min-h-12 rounded-2xl bg-white px-4 text-par-m font-semibold text-black disabled:cursor-wait disabled:opacity-50"
					v-bind:disabled="! media || isPublishing || isUploading"
					v-on:click="publish"
				>
					Publish story
				</button>
			</div>
		</div>

		<div v-if="showVideoFallback" class="absolute inset-0 z-40 flex items-end bg-black/55 px-4" style="padding-bottom: calc(var(--mobile-safe-bottom, 0px) + 6rem);">
			<div class="w-full rounded-3xl border border-white/15 bg-[#171717] p-5 shadow-2xl">
				<p class="text-par-l font-semibold">Video editing is unavailable here</p>
				<p class="mt-2 text-par-s leading-5 text-white/70">Open this story on a supported desktop browser to edit the video, or publish the original video now.</p>
				<div class="mt-5 grid grid-cols-2 gap-3">
					<button type="button" class="min-h-11 rounded-xl border border-white/20 px-3 text-par-s font-semibold" v-on:click="showVideoFallback = false">Cancel</button>
					<button type="button" class="min-h-11 rounded-xl bg-white px-3 text-par-s font-semibold text-black" v-on:click="showVideoFallback = false">Use original</button>
				</div>
			</div>
		</div>
		</div>
		<StoryMusicPicker v-bind:open="showMusicPicker" v-bind:selectedTrack="selectedMusicTrack" v-on:close="showMusicPicker = false" v-on:select="selectMusic"></StoryMusicPicker>
	</div>
</template>

<script>
	import { computed, defineComponent, onBeforeUnmount, onMounted, ref, watch } from 'vue';
	import { useRouter } from 'vue-router';
	import { useStoriesEditorStore } from '@M/store/stories/editor.store.js';
	import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
	import StoryMusicPicker from '@/kernel/vue/components/story/StoryMusicPicker.vue';

	const mobileBrowserPattern = /Android|iPhone|iPad|iPod/i;

	export default defineComponent({
		components: { StoryMusicPicker },
		setup: function() {
			const router = useRouter();
			const storiesEditorStore = useStoriesEditorStore();
			const showVideoFallback = ref(false);
			const showMusicPicker = ref(false);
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
			const publishLabel = computed(() => isPublishing.value ? 'Publishing story' : 'Uploading media');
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

			const selectMusic = (track) => {
				storiesEditorStore.setSelectedMusicTrack(track);
				showMusicPicker.value = false;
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

			const openEditor = () => {
				if(! storiesEditorStore.creativeEditorEnabled) {
					toastSuccess('Coming soon — story editing is being set up. You can publish the original photo or video now.');
					return;
				}
				if(isVideo.value && mobileBrowserPattern.test(navigator.userAgent || '')) {
					showVideoFallback.value = true;
					return;
				}

				if(! storiesEditorStore.openCreativeEditor()) {
					toastError('Story media is no longer available.');
				}
			};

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

			const leavePreview = () => {
				if(isPublishing.value || isUploading.value) return;

				storiesEditorStore.resetEditor();
				router.push({ name: 'home_index' });
			};

			return {
				media,
				isVideo,
				previewVideo,
				isPlaying,
				isSoundEnabled,
				selectedMusicTrack,
				musicIsBaked,
				showMusicPicker,
				musicError,
				isUploading,
				isPublishing,
				uploadProgress,
				publishLabel,
				showVideoFallback,
				retryMusic,
				selectMusic,
				clearMusic,
				togglePlayback,
				handlePause,
				toggleSound,
				openEditor,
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
