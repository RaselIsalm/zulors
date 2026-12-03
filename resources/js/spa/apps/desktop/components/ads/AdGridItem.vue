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
			<div class="border border-bord-pr rounded-2xl overflow-hidden shadow-xs transition-shadow hover:shadow-md">
				<div ref="mediaRoot" class="overflow-hidden relative">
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
					<span class="absolute top-3 left-3 bg-black/30 leading-none text-white backdrop-blur-xs px-2.5 py-1.5 rounded-full text-cap-s font-semibold">
						{{ $t('labels.ad') }} · Sponsored
					</span>
				</div>
				<div class="p-4">
					<h4 class="font-semibold text-par-l text-lab-pr mb-1">
						{{ adData.title }}
					</h4>
					<p class="text-lab-sc text-par-s mb-2">
						{{ adData.content }}
					</p>
					<div v-if="adData.cta_enabled && adData.click_url" class="block">
						<PrimaryPillButton v-bind:buttonText="adData.cta_text || 'Learn more'" v-bind:buttonFluid="true" buttonSize="lm"></PrimaryPillButton>
					</div>
				</div>
			</div>
		</component>
	</template>
</template>

<script>
    import { useAdViewability } from '@/kernel/services/media/ad-viewability.js';
    import PostContentImageLayout from '@/kernel/vue/components/media/image/PostContentImageLayout.vue';
	import { defineComponent, onMounted, onUnmounted, onUpdated, reactive, computed, ref } from 'vue';
	import { colibriEventBus } from '@/kernel/events/bus/index.js';
	import { revealAfterDecodedFrame } from '@/kernel/services/media/visual-frame.js';
	import { useAdMessageNavigation } from '@/kernel/services/ads/messenger.js';
	import { useAdStore } from '@D/store/ad/ad.store.js';

	import PrimaryPillButton from '@D/components/inter-ui/buttons/PrimaryPillButton.vue';

	export default defineComponent({
		setup: function() {
			const adStore = useAdStore();
			const { openMessage, openingMessage } = useAdMessageNavigation();
			const state = reactive({
				isLoading: true
			});

			let adInterval = null;
			const videoRef = ref(null);
			const hasVisualFrame = ref(false);
			let isVideoVisible = false;
			let visibilityObserver = null;
			let observedVideo = null;
			let cancelFrameReveal = () => {};

			const pauseVideo = (sourceVideo = null) => {
				if(videoRef.value && videoRef.value !== sourceVideo) videoRef.value.pause();
			};

			const playVisibleVideo = () => {
				if(! isVideoVisible || ! videoRef.value) return;
				colibriEventBus.emit('media:pause-all', videoRef.value);
				videoRef.value.play().catch(() => {});
			};

			const observeVideo = () => {
				const video = videoRef.value;
				if(! video || video === observedVideo) return;
				visibilityObserver?.disconnect();
				observedVideo = video;
				hasVisualFrame.value = false;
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
			};

			const handleVideoReady = () => {
				cancelFrameReveal();
				cancelFrameReveal = revealAfterDecodedFrame(videoRef.value, () => { hasVisualFrame.value = true; });
			};

			const adData = computed(() => {
				return adStore.ad;
			});

			const mediaRoot = ref(null);
			useAdViewability(mediaRoot, () => adData.value, 'sidebar', () => Boolean(adData.value?.qualified_view_billing));

			const fetchAd = async function() {
				await adStore.fetchAd('sidebar');
			}

			onMounted(async function() {
				colibriEventBus.on('media:pause-all', pauseVideo);
				await fetchAd();

				adInterval = setInterval(fetchAd, (1000 * 60 * 5));

				state.isLoading = false;
			});

			onUpdated(observeVideo);

			onUnmounted(function() {
				clearInterval(adInterval);
				colibriEventBus.off('media:pause-all', pauseVideo);
				visibilityObserver?.disconnect();
				cancelFrameReveal();
			});

			return {
                openMessage, openingMessage,
				adData: adData,
				state: state,
				videoRef: videoRef,
				mediaRoot,
				hasVisualFrame: hasVisualFrame,
				handleVideoReady: handleVideoReady
			}
		},
		components: { PostContentImageLayout,
			PrimaryPillButton: PrimaryPillButton
		}
	});
</script>
