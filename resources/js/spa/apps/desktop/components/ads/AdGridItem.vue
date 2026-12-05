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
            <AdCompactCreative :ad-data="adData" :ad-label="$t('labels.ad')" desktop>
                <template v-if="!adData.compact_media_url" #media>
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
					<img v-else class="w-full" v-bind:src="adData.preview_image_url" alt="Ad Creative">
                </template>
            </AdCompactCreative>
		</component>
	</template>
</template>

<script>
	import { defineComponent, onMounted, onUnmounted, onUpdated, reactive, computed, ref } from 'vue';
	import { colibriEventBus } from '@/kernel/events/bus/index.js';
	import { revealAfterDecodedFrame } from '@/kernel/services/media/visual-frame.js';
	import { useAdMessageNavigation } from '@/kernel/services/ads/messenger.js';
	import { useAdStore } from '@D/store/ad/ad.store.js';

	import AdCompactCreative from '@/kernel/vue/components/ads/AdCompactCreative.vue';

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
				hasVisualFrame: hasVisualFrame,
				handleVideoReady: handleVideoReady
			}
		},
		components: {
			AdCompactCreative: AdCompactCreative
		}
	});
</script>
