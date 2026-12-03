<template>
	<template v-if="! state.isLoading">
		<component
			v-if="adData"
			v-bind:is="adData.click_url ? 'a' : 'div'"
			v-bind:href="adData.click_url || undefined"
			v-bind:target="adData.click_url && adData.destination_type !== 'zulors_message' ? '_blank' : undefined"
			v-bind:rel="adData.click_url ? 'noopener' : undefined" :aria-busy="openingMessage || undefined" @click="openMessage($event, adData)"
			class="w-full block"
		>
			<div class="overflow-hidden relative">
				<img v-if="adData.media_type === 'video' && !hasVisualFrame && (adData.thumbnail_url || adData.preview_image_url)" v-bind:src="adData.thumbnail_url || adData.preview_image_url" alt="" aria-hidden="true" class="pointer-events-none absolute inset-0 z-10 size-full object-cover">
				<video
					v-if="adData.media_type === 'video' && adData.video_url"
					ref="videoRef"
					v-bind:class="hasVisualFrame ? 'relative w-full opacity-100' : 'relative w-full opacity-0'"
					v-bind:src="adData.video_url"
					v-bind:poster="adData.thumbnail_url || adData.preview_image_url"
					muted
					loop
					playsinline
					preload="metadata"
					v-on:loadeddata="handleVideoReady"
					v-on:playing="handleVideoReady"></video>
				<PostContentImageLayout v-else-if="adData.media_images?.length > 1" :post-media="adData.media_images" />
				<img v-else class="w-full" v-bind:src="adData.preview_image_url" alt="Ad Creative">
				<span class="absolute top-3 bg-black/20 leading-none text-white left-3 backdrop-blur-xs px-2 py-1.5 rounded-full text-cap-s">
					{{ $t('labels.ad') }} &middot; Sponsored
				</span>
			</div>
			<div class="p-4">
				<h4 class="font-semibold text-par-l text-lab-pr mb-1">
					{{ adData.headline || adData.title }}
				</h4>
				<p class="text-lab-sc text-par-s mb-2">
					{{ adData.primary_text || adData.content }}
				</p>
				<div v-if="adData.cta_enabled && adData.click_url" class="block">
					<PrimaryPillButton v-bind:buttonText="adData.cta_text" v-bind:buttonFluid="true" buttonSize="md"></PrimaryPillButton>	
				</div>
			</div>
		</component>
	</template>
</template>

<script>
    import PostContentImageLayout from '@/kernel/vue/components/media/image/PostContentImageLayout.vue';
	import { defineComponent, onMounted, onUnmounted, nextTick, reactive, ref } from 'vue';
	import { colibriEventBus } from '@/kernel/events/bus/index.js';
	import { revealAfterDecodedFrame } from '@/kernel/services/media/visual-frame.js';
	import { useAdMessageNavigation } from '@/kernel/services/ads/messenger.js';
	import { useAdStore } from '@M/store/ad/ad.store.js';

	import PrimaryPillButton from '@M/components/inter-ui/buttons/PrimaryPillButton.vue';

	export default defineComponent({
		setup: function() {
			const adStore = useAdStore();
			const { openMessage, openingMessage } = useAdMessageNavigation();
			const state = reactive({
				isLoading: true
			});

			const adData = ref(null);
			const videoRef = ref(null);
			const hasVisualFrame = ref(false);
			let isVideoVisible = false;
			let visibilityObserver = null;
			let cancelFrameReveal = () => {};

			const pauseVideo = (sourceVideo = null) => {
				if(videoRef.value && videoRef.value !== sourceVideo) videoRef.value.pause();
			};

			const playVisibleVideo = () => {
				if(! isVideoVisible || ! videoRef.value) return;
				colibriEventBus.emit('media:pause-all', videoRef.value);
				videoRef.value.play().catch(() => {});
			};

			const handleVideoReady = () => {
				cancelFrameReveal();
				cancelFrameReveal = revealAfterDecodedFrame(videoRef.value, () => { hasVisualFrame.value = true; });
			};

			onMounted(async function() {
				colibriEventBus.on('media:pause-all', pauseVideo);
				adData.value = await adStore.fetchAd();

				state.isLoading = false;
				await nextTick();
				const video = videoRef.value;
				if(! video) return;
				if(typeof IntersectionObserver === 'undefined') {
					isVideoVisible = true;
					playVisibleVideo();
					return;
				}
				visibilityObserver = new IntersectionObserver((entries) => {
					isVideoVisible = Boolean(entries[0]?.isIntersecting);
					if(isVideoVisible) playVisibleVideo();
					else video.pause();
				}, { threshold: 0.5 });
				visibilityObserver.observe(video);
			});

			onUnmounted(() => {
				colibriEventBus.off('media:pause-all', pauseVideo);
				visibilityObserver?.disconnect();
				cancelFrameReveal();
			});

			return {
                openMessage, openingMessage,
				adData: adData,
				state: state,
				videoRef: videoRef,
				hasVisualFrame: hasVisualFrame,
				handleVideoReady: handleVideoReady
			}
		},
		components: { PostContentImageLayout,
			PrimaryPillButton: PrimaryPillButton
		}
	});
</script>
