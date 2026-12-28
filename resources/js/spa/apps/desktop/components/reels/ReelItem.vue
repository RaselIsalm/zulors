<template>
	<section
        :data-post-id="postData.id" :data-post-share-count="postData.shares_count.raw" :data-post-comment-count="postData.comments_count.raw"
        v-show="!postData.meta.engagement_unavailable"
        ref="engagementRootRef"
		class="reel-desktop-slide"
		v-bind:data-reel-id="postData.hash_id"
		v-bind:class="[slideOrientationClass, { 'reel-desktop-slide--sponsored': sponsoredAd }]"
	>
		<div class="reel-desktop-grid">
			<div v-if="!sponsoredAd" class="reel-info-desktop">
				<div class="flex items-center gap-3">
					<RouterLink v-bind:to="{ name: 'profile_index', params: { id: postUser.username } }" class="inline-flex min-w-0 max-w-full flex-1 items-center gap-2.5">
						<img v-bind:src="postUser.avatar_url" v-bind:alt="postUser.username" class="size-10 shrink-0 rounded-full border border-white/20 object-cover">
						<div class="min-w-0 leading-4">
							<div class="flex min-w-0 items-center gap-1">
								<span class="truncate text-par-m font-bold text-white">
									{{ postUser.username }}
								</span>
								<VerificationBadge v-if="postUser.verified" size="xs"></VerificationBadge>
							</div>
							<p v-if="postUserCaption" class="mt-0.5 truncate text-cap-l text-white/50">
								{{ postUserCaption }}
							</p>
						</div>
					</RouterLink>
					<FollowPillButton
						v-if="!postUser.is_auth_user && postUser.meta?.relationship?.follow?.can_follow"
						class="shrink-0 !border-white/75 !bg-black/45 !text-white shadow-sm"
						buttonSize="md"
						v-bind:followableId="postUser.id"
						v-bind:relationship="postUser.meta.relationship.follow"
					></FollowPillButton>
				</div>

				<div v-if="postContent" data-reel-swipe-block tabindex="0" class="mt-4 max-h-36 overflow-y-auto overscroll-contain text-par-s leading-5 text-white/90 content-text" v-html="$mdInline(postContent)"></div>

				<div class="mt-4 flex max-w-full items-center gap-2 text-cap-l text-white/55">
					<SvgIcon name="music-note-01" type="line" classes="size-4 shrink-0"></SvgIcon>
					<span class="truncate">{{ reelAudioLabel }}</span>
				</div>
			</div>

			<div
				class="reel-stage"
				v-bind:class="stageOrientationClass"
				v-bind:style="stageStyle"
			>
				<slot name="sponsored-media" :playing="active && !isPlaybackBlocked">
					<ReelVideoPlayer
						v-if="canPlayImmediately && (active || isNext || isPrevious)"
								v-bind:key="mediaItem.id"
						v-bind:mediaItem="mediaItem"
						v-bind:postData="postData"
								v-bind:handoff="playbackHandoff"
						v-bind:active="active"
						v-bind:isNear="isNear"
						v-bind:isNext="isNext"
					v-bind:activeReady="activeReady"
					v-bind:isPrevious="isPrevious"
						v-bind:distanceFromActive="distanceFromActive"
						v-bind:blocked="isPlaybackBlocked"
						v-bind:feedSessionId="feedSessionId"
						v-bind:position="position"
								v-bind:sponsoredAdId="sponsoredAdId"
					            v-bind:mediaPresentation="sponsoredAd?.media_presentation"
						v-on:double-tap="handleDoubleTap"
						v-on:interaction="handlePlaybackInteraction"
								v-on:handoff-ready="clearPlaybackHandoff"
								v-on:playback-ready="$emit('playback-ready')"
						v-on:presentation-metadata="handlePresentationMetadata"
					></ReelVideoPlayer>
					<div v-else-if="canPlayImmediately" class="absolute inset-0 bg-black">
						<img v-if="mediaItem.poster_url || mediaItem.thumbnail_url" v-bind:src="mediaItem.poster_url || mediaItem.thumbnail_url" alt="" decoding="async" class="size-full object-contain">
					</div>

					<div v-else class="absolute inset-0 bg-black inline-flex-center overflow-hidden">
						<img v-if="mediaItem.thumbnail_url || mediaItem.poster_url || mediaItem.lqip_base64" v-bind:src="mediaItem.thumbnail_url || mediaItem.poster_url || mediaItem.lqip_base64" alt="" class="absolute inset-0 size-full object-contain opacity-50">
						<div class="absolute inset-0 bg-black/35"></div>
						<div class="relative z-10 max-w-64 px-6 text-center">
							<div class="mx-auto mb-4 size-12 rounded-full bg-white/10 inline-flex-center text-white/80">
								<SvgIcon name="video-recorder" type="line" classes="size-6"></SvgIcon>
							</div>
							<p class="text-par-s text-white/75">
								{{ fallbackText }}
							</p>
						</div>
					</div>
				</slot>

				<button
					v-if="isPlaybackBlocked"
					type="button"
					v-on:click.stop="revealSensitiveContent"
					class="absolute inset-0 z-20 bg-black/75 backdrop-blur-xl flex flex-col px-10 py-10 text-white"
				>
					<div class="mt-auto mb-3 inline-flex justify-center text-white/90">
						<SvgIcon name="eye-off" type="line" classes="size-11"></SvgIcon>
					</div>
					<h3 class="text-par-l font-bold text-center">
						{{ $t('labels.sensitive_content.title') }}
					</h3>
					<p class="text-par-s text-white/80 text-center mt-2">
						{{ $t('labels.sensitive_content.description') }}
					</p>
					<div class="mt-auto border-t border-white/25 pt-4 text-cap-l font-semibold text-center">
						{{ $t('labels.sensitive_content.button') }}
					</div>
				</button>

				<ReactionBurst
					v-if="state.reactionBurst.visible"
					v-bind:key="state.reactionBurst.key"
					v-bind:imageUrl="state.reactionBurst.imageUrl"
				></ReactionBurst>
				<AdReelOverlay v-if="sponsoredAd" v-bind:adData="sponsoredAd" v-on:hide="$emit('hide-ad')"></AdReelOverlay>

				<div class="pointer-events-none absolute inset-x-0 bottom-0 z-10 hidden h-1/2 bg-gradient-to-t from-black/85 via-black/35 to-transparent reel-info-gradient"></div>

				<div v-if="!sponsoredAd" class="reel-info-mobile absolute left-2 right-2 bottom-2 z-20">
					<div class="mb-3 flex max-w-full items-center gap-3">
						<RouterLink v-bind:to="{ name: 'profile_index', params: { id: postUser.username } }" class="inline-flex min-w-0 flex-1 items-center gap-2">
							<img v-bind:src="postUser.avatar_url" v-bind:alt="postUser.username" class="size-9 shrink-0 rounded-full border border-white/30 object-cover">
							<span class="min-w-0 truncate text-par-m font-bold text-white">
								{{ postUser.username }}
							</span>
							<VerificationBadge v-if="postUser.verified" size="xs"></VerificationBadge>
						</RouterLink>
						<FollowPillButton
							v-if="!postUser.is_auth_user && postUser.meta?.relationship?.follow?.can_follow"
							class="shrink-0 !border-white/75 !bg-black/45 !text-white shadow-sm"
							buttonSize="sm"
							v-bind:followableId="postUser.id"
							v-bind:relationship="postUser.meta.relationship.follow"
						></FollowPillButton>
					</div>

					<div v-if="postContent" class="text-par-s leading-5 text-white/95 line-clamp-3 content-text" v-html="$mdInline(postContent)"></div>

					<div class="reel-audio-label mt-3 inline-flex max-w-full items-center gap-2 rounded-full bg-white/10 px-3 py-1 text-cap-l text-white/80 backdrop-blur">
						<SvgIcon name="music-note-01" type="line" classes="size-4 shrink-0"></SvgIcon>
						<span class="truncate">{{ reelAudioLabel }}</span>
					</div>
				</div>
			</div>

			<div class="reel-actions">
				<div class="relative inline-flex flex-col items-center gap-1 text-white">
					<ReactionActionButton
						ref="reactionButtonRef"
						v-bind:active="hasHeartReaction"
						v-bind:selectedImageUrl="selectedReactionImageUrl"
						v-bind:iconClasses="'size-8'"
						v-bind:buttonClass="'reel-action-button outline-hidden cursor-pointer'"
						v-on:toggle="toggleDefaultReaction"
					>
						<template #picker>
							<div class="absolute bottom-full right-0 z-40 mb-2" v-on:click.stop>
								<ReactionsPicker v-on:add="addReaction"></ReactionsPicker>
							</div>
						</template>
					</ReactionActionButton>
					<ReactionPeopleTrigger :post-hash="postData.hash_id"><span class="reel-action-count font-semibold leading-none">{{ reactionCountLabel }}</span></ReactionPeopleTrigger>
					<span v-if="testReactionCount" class="max-w-20 text-center text-xs leading-tight">
						{{ $t('labels.test_reaction_count', { formatted: formatReelCount(testReactionCount) }, testReactionCount) }}
					</span>
				</div>

				<RouterLink v-bind:to="{ name: 'publication_index', params: { hash_id: postData.hash_id }, query: sponsoredAd ? { ad_id: sponsoredAd.id, delivery_id: sponsoredAd.delivery_id, ad_placement: 'reels' } : {} }" class="reel-action-button">
					<SvgIcon name="message-circle-02" type="line" classes="size-8 text-white"></SvgIcon>
					<span>{{ formatReelCount(postData.comments_count) }}</span>
				</RouterLink>

				<div class="relative">
					<button type="button" v-on:click.stop="sharePost" v-bind:aria-label="$t('labels.share_post')" class="reel-action-button">
						<SvgIcon name="share-06" type="line" classes="size-8 text-white"></SvgIcon>
						<span>{{ formatReelCount(postData.shares_count) }}</span>
					</button>

					<div v-if="state.isShareOpen" v-outside-click="closeShare" class="reel-action-panel absolute bottom-0 right-full z-40">
						<PublicationShare v-bind:postLink="postLink"></PublicationShare>
					</div>
				</div>

				<button type="button" v-on:click.stop="bookmarkPost" v-bind:aria-label="$t('labels.bookmarks')" class="reel-action-button">
					<SvgIcon v-bind:name="postData.meta.activity.bookmarked ? 'bookmark-minus' : 'bookmark'" type="line" classes="size-8 text-white"></SvgIcon>
					<span>{{ formatReelCount(postData.bookmarks_count) }}</span>
				</button>

				<div class="relative">
					<ViewsCounter :enabled="postData.meta.post_engagement?.insights" :post-hash="postData.hash_id" :counter-value="formatReelCount(postData.views_count)" />
					<button v-if="!sponsoredAd" type="button" v-on:click.stop="toggleMenu" v-bind:aria-label="$t('labels.more')" class="reel-action-button">
						<SvgIcon name="dots-horizontal" type="solid" classes="size-8 text-white"></SvgIcon>
					</button>

					<div v-if="state.isMenuOpen" v-outside-click="closeMenu" class="reel-action-panel absolute bottom-0 right-full z-40 w-56 max-h-[min(65dvh,400px)] overflow-y-auto rounded-lg border border-white/10 bg-[#111417]/95 py-1 text-white shadow-xl backdrop-blur">
						<RouterLink v-bind:to="{ name: 'publication_index', params: { hash_id: postData.hash_id }}" class="flex items-center gap-2 px-4 py-3 text-par-s hover:bg-white/10">
							<SvgIcon name="arrow-up-right" type="line" classes="size-4"></SvgIcon>
							{{ $t('dd.post.open_post') }}
						</RouterLink>
						<button type="button" v-on:click="copyLink" class="flex w-full items-center gap-2 px-4 py-3 text-left text-par-s hover:bg-white/10">
							<SvgIcon name="copy-06" type="line" classes="size-4"></SvgIcon>
							{{ $t('dd.post.copy_link') }}
						</button>
						<button v-if="postContent" type="button" v-on:click="copyContent" class="flex w-full items-center gap-2 px-4 py-3 text-left text-par-s hover:bg-white/10">
							<SvgIcon name="type-01" type="line" classes="size-4"></SvgIcon>
							{{ $t('dd.copy_text') }}
						</button>
						<button
							type="button"
							v-on:click="markNotInterested"
							class="flex w-full items-center gap-2 px-4 py-3 text-left text-par-s hover:bg-white/10"
							v-bind:class="{ 'cursor-wait opacity-70': state.isApplyingFeedback }"
						>
							<SvgIcon name="minus-circle" type="solid" classes="size-4"></SvgIcon>
							{{ $t('dd.post.not_interested') }}
						</button>
						<button
							type="button"
							v-on:click="hideReel"
							class="flex w-full items-center gap-2 px-4 py-3 text-left text-par-s hover:bg-white/10"
							v-bind:class="{ 'cursor-wait opacity-70': state.isApplyingFeedback }"
						>
							<SvgIcon name="eye-off" type="line" classes="size-4"></SvgIcon>
							{{ $t('dd.post.hide_reel') }}
						</button>
						<button v-if="canReportPost" type="button" v-on:click="reportPost" class="flex w-full items-center gap-2 px-4 py-3 text-left text-par-s text-red-900 hover:bg-white/10">
							<SvgIcon name="annotation-alert" type="line" classes="size-4"></SvgIcon>
							{{ $t('dd.post.report_post') }}
						</button>
					</div>
				</div>

				<img v-bind:src="postUser.avatar_url" v-bind:alt="postUser.username" class="reel-action-avatar mt-1 size-8 rounded-md border border-white/20 object-cover">
			</div>
		</div>
	</section>
</template>

<script>
import ViewsCounter from '@/kernel/vue/components/general/counters/ViewsCounter.vue';
	import { computed, defineComponent, defineAsyncComponent, onMounted, onUnmounted, reactive, ref } from 'vue';
	import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
    import { recordSponsoredSocialEvent } from '@/kernel/services/ads/sponsored-social.js';
	import { colibriEventBus } from '@/kernel/events/bus/index.js';
	import { acceptPostMutationResponse, publishPostEngagement, usePostEngagementSync } from '@/kernel/vue/composables/post-engagement/index.js';
	import { applyOptimisticReaction } from '@/kernel/services/reactions/optimistic.js';
	import { formatReelCount } from '@/kernel/services/media/reel-count.js';
	import { getReactionCount, getTestReactionCount } from '@/kernel/services/reactions/counts.js';
	import { MediaStatusUtils } from '@/kernel/enums/post/media.status.js';
	import { canPlayVideoImmediately } from '@/kernel/services/media/immediate-video-playback.js';
	import { sendFeedFeedbackEvent } from '@/kernel/services/timeline-feedback/index.js';
	import { normalizeVideoDimensions } from '@/kernel/services/media/video-metadata.js';
	import { useExploreReelsStore } from '@D/store/explore/reels.store.js';
	import { reactionImageUrl } from '@/kernel/services/reactions/story-optimistic.js';

	import ReelVideoPlayer from '@D/components/reels/ReelVideoPlayer.vue';
	import SvgIcon from '@/kernel/vue/components/icons/SvgIcon.vue';
	import ReactionActionButton from '@/kernel/vue/components/reactions/ReactionActionButton.vue';
	import ReactionBurst from '@/kernel/vue/components/reactions/ReactionBurst.vue';
	import ReactionsPicker from '@D/components/reactions/ReactionsPicker.vue';
	import VerificationBadge from '@/kernel/vue/components/general/badges/VerificationBadge.vue';
	import FollowPillButton from '@D/components/inter-ui/buttons/follows/FollowPillButton.vue';
	import AdReelOverlay from '@/kernel/vue/components/ads/AdReelOverlay.vue';

	const defaultReactionId = '2764-fe0f';
	const minReelAspectRatio = 9 / 16;
	const maxReelAspectRatio = 16 / 9;

	const clampAspectRatio = (ratio) => {
		const numericRatio = Number(ratio || 0);

		if(! Number.isFinite(numericRatio) || numericRatio <= 0) {
			return minReelAspectRatio;
		}

		return numericRatio;
	};

	export default defineComponent({
		emits: ['interaction', 'hide-ad', 'playback-ready'],
		props: {
			postData: {
				type: Object,
				required: true
			},
			active: {
				type: Boolean,
				default: false
			},
			isNear: {
				type: Boolean,
				default: false
			},
			isNext: {
				type: Boolean,
				default: false
			},
			activeReady: { type: Boolean, default: true },
			isPrevious: { type: Boolean, default: false },
			distanceFromActive: {
				type: Number,
				default: 0
			},
			position: {
				type: Number,
				default: 0
			},
			feedSessionId: {
				type: String,
				default: ''
			},
			sponsoredAdId: {
				type: Number,
				default: 0
			},
			sponsoredAd: {
				type: Object,
				default: null
			}
		},
		setup: function(props, context) {
			const state = reactive({
				sensitiveRevealed: false,
				reactionBurst: {
					visible: false,
					key: 0,
					imageUrl: ''
				},
				isShareOpen: false,
				isMenuOpen: false,
				isReacting: false,
				isApplyingFeedback: false,
				presentationMetadata: {},
				viewportWidth: typeof window !== 'undefined' ? window.innerWidth : 1440,
				viewportHeight: typeof window !== 'undefined' ? window.innerHeight : 900
			});
			const reactionButtonRef = ref(null);
			let reactionBurstTimeout = null;
			const reelsStore = useExploreReelsStore();

			const postData = computed(() => {
				return props.postData;
			});
			usePostEngagementSync(postData);

			const mediaItem = computed(() => {
				return postData.value.relations?.media?.[0] || {};
			});

			const playbackHandoff = computed(() => {
				return reelsStore.playbackHandoff?.mediaId == mediaItem.value.id
					? reelsStore.playbackHandoff
					: null;
			});

			const clearPlaybackHandoff = (mediaId) => {
				reelsStore.clearPlaybackHandoff(mediaId);
			};

			const postUser = computed(() => {
				return postData.value.relations?.user || {};
			});

			const postLink = computed(() => {
				return base_url(`publication/${postData.value.hash_id}`);
			});

			const postContent = computed(() => {
				return postData.value.content || '';
			});

			const postUserCaption = computed(() => {
				return postUser.value.caption || postData.value.date?.time_ago || '';
			});

			const reelAudioLabel = computed(() => {
				const timeLabel = postData.value.date?.time_ago;
				const authorLabel = postUser.value.name || postUser.value.username || __t('labels.reels');

				return timeLabel ? `${authorLabel} · ${timeLabel}` : authorLabel;
			});

			const mediaPresentationMetadata = computed(() => {
				return {
					...(mediaItem.value.metadata || {}),
					...(state.presentationMetadata || {})
				};
			});

			const mediaAspectRatio = computed(() => {
				if(props.sponsoredAd) return minReelAspectRatio;
				const metadata = mediaPresentationMetadata.value;
				const dimensions = normalizeVideoDimensions(metadata);

				if(dimensions?.aspect_ratio) {
					return clampAspectRatio(dimensions.aspect_ratio);
				}

				return metadata?.is_portrait === false ? maxReelAspectRatio : minReelAspectRatio;
			});

			const stageOrientation = computed(() => {
				const ratio = mediaAspectRatio.value;

				if(ratio > 1.2) {
					return 'landscape';
				}

				if(ratio >= 0.85) {
					return 'square';
				}

				return 'portrait';
			});

			const stageStyle = computed(() => {
				const ratio = mediaAspectRatio.value;
				const viewportWidth = Number(state.viewportWidth || 1440);
				const viewportHeight = Number(state.viewportHeight || 900);
				const compact = viewportWidth <= 1180 || viewportHeight <= 560;
				const height = Math.max(1, Math.min(viewportHeight - (compact ? 72 : 40), 900));
				return {
					width: `min(100%, ${height * ratio}px)`,
					aspectRatio: String(ratio)
				};
			});

			const canPlayImmediately = computed(() => canPlayVideoImmediately(mediaItem.value));

			const isPlaybackBlocked = computed(() => {
				return Boolean(postData.value.meta?.is_sensitive) && ! state.sensitiveRevealed;
			});

			const reactions = computed(() => postData.value.relations?.reactions || []);
			const reactionCount = computed(() => reactions.value.reduce((total, item) => total + getReactionCount(item), 0));
			const testReactionCount = computed(() => getTestReactionCount(reactions.value));

			const hasReacted = computed(() => {
				return (postData.value.relations?.reactions || []).some((reactionItem) => {
					return Boolean(reactionItem.has_reacted);
				});
			});

			const hasHeartReaction = computed(() => {
				return (postData.value.relations?.reactions || []).some((reactionItem) => {
					return reactionItem.unified_id === defaultReactionId && Boolean(reactionItem.has_reacted);
				});
			});

			const selectedReactionImageUrl = computed(() => {
				return (postData.value.relations?.reactions || []).find((reactionItem) => {
					return Boolean(reactionItem.has_reacted);
				})?.image_url || '';
			});


			const triggerReactionBurst = (imageUrl = '') => {
				if(reactionBurstTimeout) {
					clearTimeout(reactionBurstTimeout);
				}

				state.reactionBurst = {
					visible: true,
					key: Date.now(),
					imageUrl: imageUrl || ''
				};

				reactionBurstTimeout = setTimeout(() => {
					state.reactionBurst.visible = false;
					reactionBurstTimeout = null;
				}, 500);
			};

			const haptic = () => {
				if(typeof navigator !== 'undefined' && typeof navigator.vibrate === 'function') {
					navigator.vibrate(10);
				}
			};

			const addReaction = (reactionId) => {
				if(state.isReacting) {
					return;
				}

				const currentReaction = (postData.value.relations?.reactions || []).find((reactionItem) => {
					return Boolean(reactionItem.has_reacted);
				});
				const willReact = currentReaction?.unified_id !== reactionId;

				if(willReact) {
					haptic();
					triggerReactionBurst(reactionId === defaultReactionId ? '' : reactionImageUrl(reactionId));
				}

				reactionButtonRef.value?.closePicker?.();
				state.isReacting = true;
				const rollbackReaction = applyOptimisticReaction(postData.value, reactionId);
				colibriEventBus.emit('timeline:post-updated', postData.value);

				colibriAPI().userTimeline().postMutation(postData.value.meta.post_engagement?.mutations).withCampaign(props.sponsoredAd, 'reels').with({
					unified_id: reactionId,
					post_id: postData.value.id
				}).sendTo('post/reaction/add').then((response) => {
                        if (!acceptPostMutationResponse(postData.value,response)) return;
					postData.value.relations.reactions = response.data.data;
					publishPostEngagement(postData.value, { reactions: response.data.data });
                    if(response.data.data?.some?.(item => item.has_reacted)) recordSponsoredSocialEvent(props.sponsoredAd, 'reels', 'like', postData.value.meta?.post_engagement?.mutations);
					colibriEventBus.emit('timeline:post-updated', postData.value);
				}).catch((error) => {
					rollbackReaction();
					colibriEventBus.emit('timeline:post-updated', postData.value);

					if(error.response) {
						toastError(error.response.data.message);
					}
				}).finally(() => {
					state.isReacting = false;
				});
			};

			const ensureFeedContinuity = async () => {
				if(! reelsStore.posts.length) {
					await reelsStore.refreshFirstPage({
						refreshReason: 'feedback'
					}).catch(() => {});

					return;
				}

				if(reelsStore.posts.length <= Math.max(6, Number(props.position || 0) + 3)) {
					await reelsStore.loadNextPage().then((response) => {
						reelsStore.appendPosts(response.data.data);
					}).catch(() => {});
				}
			};

			const applyFeedbackAction = async (eventType, successMessage) => {
				if(state.isApplyingFeedback) {
					return;
				}

				state.isMenuOpen = false;
				state.isApplyingFeedback = true;
				context.emit('interaction', {
					postId: postData.value.id,
					eventType: eventType
				});

				const snapshot = reelsStore.applyFeedbackSuppression(postData.value.id, 'feedback');

				try {
					await sendFeedFeedbackEvent({
						eventType: eventType,
						postId: postData.value.id,
						sessionId: props.feedSessionId,
						feedType: 'reels',
						source: 'reels',
						position: props.position,
						refreshReason: 'feedback'
					});

					toastSuccess(successMessage);
					await ensureFeedContinuity();
				} catch (error) {
					reelsStore.rollbackFeedbackSuppression(snapshot);
					toastError(error.response?.data?.message || __t('labels.something_went_wrong'));
				} finally {
					state.isApplyingFeedback = false;
				}
			};

			const refreshViewportSize = () => {
				state.viewportWidth = window.innerWidth;
				state.viewportHeight = window.innerHeight;
			};
			const syncReactions = (updatedPost) => {
				if (Number(updatedPost?.engagement_version||0)>=Number(postData.value.engagement_version||0) && updatedPost?.hash_id === postData.value.hash_id && Array.isArray(updatedPost.relations?.reactions)) {
					postData.value.relations.reactions = updatedPost.relations.reactions;
				}
			};

			onMounted(() => {
				refreshViewportSize();
				window.addEventListener('resize', refreshViewportSize);
				colibriEventBus.on('timeline:post-updated', syncReactions);
			});

			onUnmounted(() => {
				window.removeEventListener('resize', refreshViewportSize);
				colibriEventBus.off('timeline:post-updated', syncReactions);

				if(reactionBurstTimeout) {
					clearTimeout(reactionBurstTimeout);
				}
			});

			return {
				state: state,
				reactionButtonRef: reactionButtonRef,
				postData: postData,
				mediaItem: mediaItem,
				playbackHandoff: playbackHandoff,
				clearPlaybackHandoff: clearPlaybackHandoff,
				postUser: postUser,
				postLink: postLink,
				postContent: postContent,
				postUserCaption: postUserCaption,
				reelAudioLabel: reelAudioLabel,
				stageStyle: stageStyle,
				stageOrientationClass: computed(() => {
					return `reel-stage--${stageOrientation.value}`;
				}),
				slideOrientationClass: computed(() => {
					return `reel-desktop-slide--${props.sponsoredAd?.media_presentation?.reels?.approved ? 'portrait' : stageOrientation.value}`;
				}),
				canPlayImmediately: canPlayImmediately,
				isPlaybackBlocked: isPlaybackBlocked,
				hasReacted: hasReacted,
				hasHeartReaction: hasHeartReaction,
				selectedReactionImageUrl: selectedReactionImageUrl,
				testReactionCount,
				formatReelCount,
				reactionCountLabel: computed(() => {
					return formatReelCount(reactionCount.value);
				}),
				fallbackText: computed(() => {
					if(mediaItem.value?.metadata?.playback_state === 'failed' || mediaItem.value?.metadata?.processing_state === 'failed') {
						return __t('labels.video_processing_failed');
					}

					return __t('labels.video_processing');
				}),
				canReportPost: computed(() => {
					return postData.value.meta?.permissions?.can_report;
				}),
				revealSensitiveContent: () => {
					state.sensitiveRevealed = true;
				},
				handleDoubleTap: () => {
					if(! hasHeartReaction.value) {
						addReaction(defaultReactionId);
					}
					else {
						triggerReactionBurst('');
					}
				},
				handlePlaybackInteraction: (signal) => {
					context.emit('interaction', signal);
				},
				handlePresentationMetadata: (metadata) => {
					state.presentationMetadata = metadata || {};
				},
				toggleDefaultReaction: () => {
					addReaction(defaultReactionId);
				},
				sharePost: () => {
					colibriAPI().userTimeline().postMutation(postData.value.meta.post_engagement?.mutations).withCampaign(props.sponsoredAd, 'reels').with({
						id: postData.value.id
					}).sendTo('post/share/add').then((response) => {
                        if (!acceptPostMutationResponse(postData.value,response)) return;
						postData.value.shares_count = response.data.data.shares_count;
						publishPostEngagement(postData.value, { shares_count: response.data.data.shares_count });
                        recordSponsoredSocialEvent(props.sponsoredAd, 'reels', 'share', postData.value.meta?.post_engagement?.mutations);
					}).catch((error) => {
						if(error.response) {
							toastError(error.response.data.message);
						}
					});

					state.isShareOpen = true;
				},
				closeShare: () => {
					state.isShareOpen = false;
				},
				bookmarkPost: () => {
					colibriAPI().userTimeline().postMutation(postData.value.meta.post_engagement?.mutations).withCampaign(props.sponsoredAd, 'reels').with({
						id: postData.value.id
					}).sendTo('post/bookmarks/add').then((response) => {
                        if (!acceptPostMutationResponse(postData.value,response)) return;
						publishPostEngagement(postData.value, { bookmarked: response.data.data.bookmarked, bookmarks_count: response.data.data.bookmarks_count });
                        if(response.data.data.bookmarked) recordSponsoredSocialEvent(props.sponsoredAd, 'reels', 'save', postData.value.meta?.post_engagement?.mutations);

						if(response.data.data.bookmarked) {
							toastSuccess(__t('toast.post.bookmarked'));
						}
						else {
							toastSuccess(__t('toast.post.unbookmarked'));
						}

						colibriEventBus.emit('timeline:post-updated', postData.value);
					}).catch((error) => {
						if(error.response) {
							toastError(error.response.data.message);
						}
					});
				},
				toggleMenu: () => {
					state.isMenuOpen = ! state.isMenuOpen;
				},
				closeMenu: () => {
					state.isMenuOpen = false;
				},
				copyLink: () => {
					state.isMenuOpen = false;
					navigator.clipboard.writeText(postLink.value).then(() => {
						toastSuccess(__t('toast.post.link_copied'));
					});
				},
				copyContent: () => {
					state.isMenuOpen = false;
					navigator.clipboard.writeText(postContent.value).then(() => {
						toastSuccess(__t('toast.post.content_copied'));
					});
				},
				reportPost: () => {
					state.isMenuOpen = false;
					colibriEventBus.emit('report:open', {
						type: 'post',
						reportableId: postData.value.id
					});
				},
				markNotInterested: () => {
					applyFeedbackAction('post_not_interested', __t('toast.post.show_fewer_reels'));
				},
				hideReel: () => {
					applyFeedbackAction('post_hide', __t('toast.post.reel_hidden'));
				}
			};
		},
		components: {
            ViewsCounter,
            ReactionPeopleTrigger: defineAsyncComponent(() => import('@/kernel/vue/components/reactions/ReactionPeopleTrigger.vue')),
			ReelVideoPlayer: ReelVideoPlayer,
			FollowPillButton: FollowPillButton,
			SvgIcon: SvgIcon,
			ReactionActionButton: ReactionActionButton,
			ReactionBurst: ReactionBurst,
			ReactionsPicker: ReactionsPicker,
			VerificationBadge: VerificationBadge,
			AdReelOverlay: AdReelOverlay,
			PublicationShare: defineAsyncComponent(() => {
				return import('@D/components/timeline/feed/parts/share/PublicationShare.vue');
			})
		}
	});
</script>

<style scoped>
	.reel-desktop-slide {
		position: relative;
		display: flex;
		height: 100%;
		min-height: 0;
		scroll-snap-align: start;
		scroll-snap-stop: always;
		align-items: center;
		justify-content: center;
		overflow: hidden;
		padding: 20px 84px 20px 32px;
		color: white;
	}
	.reel-desktop-grid {
		display: grid;
		grid-template-columns: minmax(180px, 260px) minmax(0, 1fr) 64px;
		align-items: center;
		column-gap: 16px;
		width: 100%;
		max-width: 1320px;
		height: 100%;
		min-height: 0;
	}
	.reel-info-desktop {
		align-self: end;
		min-width: 0;
		max-height: 100%;
		overflow-y: auto;
		padding-bottom: 8px;
	}
	.reel-stage {
		position: relative;
		justify-self: center;
		max-width: 100%;
		max-height: 100%;
		overflow: hidden;
		border: 1px solid rgba(255, 255, 255, 0.2);
		border-radius: 4px;
		background: #000;
		box-shadow: 0 24px 70px rgba(0, 0, 0, 0.42);
	}
	.reel-actions {
		position: relative;
		z-index: 20;
		align-self: center;
		display: flex;
		flex-direction: column;
		align-items: center;
		gap: clamp(2px, 1.4dvh, 14px);
		min-width: 0;
		max-height: 100%;
	}
	.reel-action-button {
		display: inline-flex;
		min-width: 44px;
		min-height: 44px;
		flex-direction: column;
		align-items: center;
		justify-content: center;
		gap: 3px;
		color: white;
		font-size: clamp(12px, .75rem, 16px);
		font-weight: 700;
		line-height: 1;
		text-align: center;
		text-shadow: 0 1px 12px rgba(0, 0, 0, 0.6);
		transition: opacity 150ms ease, transform 150ms ease;
	}
	.reel-action-button:hover { opacity: .82; transform: translateY(-1px); }
	.reel-info-mobile { display: none; }
	.reel-desktop-slide--landscape .reel-desktop-grid,
	.reel-desktop-slide--sponsored .reel-desktop-grid { grid-template-columns: minmax(0, 1fr) 64px; }
	.reel-desktop-slide--landscape .reel-info-desktop { display: none; }
	.reel-desktop-slide--landscape .reel-info-mobile,
	.reel-desktop-slide--landscape .reel-info-gradient { display: block; }
	@media (max-width: 1180px), (max-height: 560px) {
		.reel-desktop-slide { padding: 60px 76px 12px 12px; }
		.reel-desktop-grid,
		.reel-desktop-slide--landscape .reel-desktop-grid,
		.reel-desktop-slide--sponsored .reel-desktop-grid { grid-template-columns: minmax(0, 1fr) 56px; gap: 8px; }
		.reel-info-desktop { display: none; }
		.reel-info-mobile, .reel-info-gradient { display: block; }
		.reel-info-mobile { max-height: calc(100% - 56px); overflow-y: auto; overflow-wrap: anywhere; }
		.reel-audio-label { display: none; }
	}
	@media (max-height: 500px) {
		.reel-actions { gap: 4px; }
		.reel-actions :deep(.size-8) { width: 24px; height: 24px; }
		.reel-action-avatar { display: none; }
		.reel-info-mobile .line-clamp-3 { -webkit-line-clamp: 1; }
	}
	@media (max-width: 560px) {
		.reel-desktop-slide { padding: 60px 48px 8px 8px; }
		.reel-desktop-grid, .reel-desktop-slide--landscape .reel-desktop-grid,
		.reel-desktop-slide--sponsored .reel-desktop-grid { grid-template-columns: minmax(0, 1fr) 48px; gap: 4px; }
		.reel-action-panel { max-width: calc(100vw - 110px); }
	}
</style>
