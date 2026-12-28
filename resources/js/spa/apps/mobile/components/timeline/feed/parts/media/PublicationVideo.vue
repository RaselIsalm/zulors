<template>
	<div class="flex w-full">
		<PublicationVideoProcessing
			v-if="!canPlayImmediately"
			v-bind:mediaItem="mediaItem"
			v-bind:isPortrait="isPortrait"
			v-bind:aspectRatio="mediaAspectRatio"></PublicationVideoProcessing>

		<div v-else
			ref="mediaViewportRef"
			v-bind:style="mediaFrameStyle"
		class="relative w-full overflow-hidden bg-black">
			<img v-if="posterUrl" v-bind:src="posterUrl" alt="" aria-hidden="true" v-bind:loading="isPriority ? 'eager' : 'lazy'" v-bind:fetchpriority="isPriority ? 'high' : 'auto'" decoding="async" class="pointer-events-none absolute inset-0 size-full object-cover" v-on:load="readPoster">
			<VideoPlayer
				v-if="isNearViewport"
				v-bind:key="mediaItem.id"
				v-bind:postId="mediaItem.mediaable_id"
				v-bind:mediaId="mediaItem.id"
				v-bind:resumeOnRemount="true"
				v-bind:mediaItem="mediaItem"
				v-bind:thumbnailUrl="posterUrl"
			v-bind:duration="mediaItem.metadata?.duration"
				v-bind:isPortrait="isPortrait"
				v-bind:metadata="mediaItem.metadata"
				v-bind:aspectRatio="mediaAspectRatio"
			v-bind:sponsoredFeed="sponsoredFeed"
			v-on:video-dimensions="videoDimensions = $event"
				v-bind:surfaceClickAction="openReelsOnTap ? 'emit' : 'toggle'"
			v-on:surface-click="$emit('open-reels', $event)"
			v-on:playback-visible="$emit('playback-visible')"
			></VideoPlayer>
		</div>
	</div>
</template>

<script>
	import { defineComponent, computed, defineAsyncComponent, onMounted, onUnmounted, ref, watch } from 'vue';
	import { useNearViewport } from '@/kernel/vue/composables/near-viewport/index.js';
	import { useTimelineStore } from '@M/store/timeline/timeline.store.js';
	import { useAuthStore } from '@M/store/auth/auth.store.js';
	import { MediaStatusUtils } from '@/kernel/enums/post/media.status.js';
	import { canPlayVideoImmediately } from '@/kernel/services/media/immediate-video-playback.js';
	import { colibriEventBus } from '@/kernel/events/bus/index.js';
	import { isVideoPortrait, normalizeVideoAspectRatio } from '@/kernel/services/media/video-metadata.js';
	import { campaignFeedVideoStyle } from '@/kernel/services/media/ad-presentation.js';
	import BRD from '@/kernel/websockets/brd/index.js';

	export default defineComponent({
		emits: ['open-reels', 'playback-visible'],
		props: {
			postMedia: {
                type: Object,
                default: {}
            },
			sponsoredFeed: { type: Boolean, default: false },
			isPriority: { type: Boolean, default: false },
			openReelsOnTap: {
				type: Boolean,
				default: false
			}
		},
		setup: function(props) {
			const { targetRef: mediaViewportRef, isNearViewport } = useNearViewport({ rootMargin: '1200px 0px' });
			const timelineStore = useTimelineStore();
			const authStore = useAuthStore();
			const mediaItem = computed(() => {
				return props.postMedia[0] || {};
			});
			const posterUrl = computed(() => mediaItem.value.thumbnail_url || mediaItem.value.poster_url || mediaItem.value.lqip_base64 || '');
			const videoDimensions = ref(null);
			const posterDimensions = ref(null);
			const readPoster = ({ target }) => {
				if(!props.sponsoredFeed) return;
				posterDimensions.value = { url: posterUrl.value, width: target.naturalWidth, height: target.naturalHeight };
			};
			watch(() => [mediaItem.value.id, mediaItem.value.source_url], () => { videoDimensions.value = null; });
			const canPlayImmediately = computed(() => canPlayVideoImmediately(mediaItem.value));

			const replaceCurrentMedia = (mediaData) => {
				if(! mediaData?.id || mediaData.mediaable_id != mediaItem.value.mediaable_id || mediaData.id != mediaItem.value.id) {
					return;
				}

				const mediaIndex = Array.isArray(props.postMedia)
					? props.postMedia.findIndex((item) => item.id == mediaData.id)
					: -1;

				if(mediaIndex !== -1) {
					props.postMedia.splice(mediaIndex, 1, mediaData);
				}

				else if(mediaItem.value?.id) {
					Object.assign(mediaItem.value, mediaData);
				}

				timelineStore.setPostMedia(mediaData);
			};

			const syncMediaEvent = (event) => {
				replaceCurrentMedia(event?.data || event);
			};

			onMounted(() => {
				if(window.ColibriBRD) {
					ColibriBRD.channel(BRD.getChannel('PUBLIC_TIMELINE')).listen(BRD.getEvent('TIMELINE_MEDIA_PROCESSED'), syncMediaEvent);
					ColibriBRD.private(BRD.getChannel('AUTH_USER', [authStore.userData.id])).listen(BRD.getEvent('TIMELINE_MEDIA_UPDATED'), syncMediaEvent);
				}

				colibriEventBus.on('timeline:media-updated', syncMediaEvent);
			});

			onUnmounted(() => {
				if(window.ColibriBRD) {
					ColibriBRD.channel(BRD.getChannel('PUBLIC_TIMELINE')).stopListening(BRD.getEvent('TIMELINE_MEDIA_PROCESSED'), syncMediaEvent);
					ColibriBRD.private(BRD.getChannel('AUTH_USER', [authStore.userData.id])).stopListening(BRD.getEvent('TIMELINE_MEDIA_UPDATED'), syncMediaEvent);
				}

				colibriEventBus.off('timeline:media-updated', syncMediaEvent);
			});

			const isPortrait = computed(() => {
				return isVideoPortrait(mediaItem.value.metadata, Boolean(mediaItem.value.metadata?.is_portrait));
			});

			const mediaAspectRatio = computed(() => {
				return normalizeVideoAspectRatio(mediaItem.value.metadata, isPortrait.value);
			});

			const mediaFrameStyle = computed(() => {
				if (!props.sponsoredFeed) return { aspectRatio: String(mediaAspectRatio.value) };
				const posterSize = posterDimensions.value?.url === posterUrl.value ? posterDimensions.value : null;
				return campaignFeedVideoStyle(mediaItem.value.metadata, videoDimensions.value, posterSize);
			});

			return {
				mediaItem: mediaItem,
				posterUrl: posterUrl,
				readPoster: readPoster,
				videoDimensions: videoDimensions,
				mediaViewportRef: mediaViewportRef,
				isNearViewport: isNearViewport,
				canPlayImmediately: canPlayImmediately,
				MediaStatusUtils: MediaStatusUtils,
				isPortrait: isPortrait,
				mediaAspectRatio: mediaAspectRatio,
				mediaFrameStyle: mediaFrameStyle
			};
		},
		components: {
			VideoPlayer: defineAsyncComponent(() => import('@M/components/players/video/VideoPlayer.vue')),
			PublicationVideoProcessing: defineAsyncComponent(() => {
                return import('@M/components/timeline/feed/parts/media/state/PublicationVideoProcessing.vue');
            })
		}
	});
</script>
