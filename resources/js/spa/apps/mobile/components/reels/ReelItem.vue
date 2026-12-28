<template>
	<section
        :data-post-id="postData.id" :data-post-share-count="postData.shares_count.raw" :data-post-comment-count="postData.comments_count.raw"
        v-show="!postData.meta.engagement_unavailable"
		ref="reelRootRef"
		v-bind:data-reel-id="postData.hash_id"
		class="reel-mobile-slide relative h-full snap-start snap-always overflow-hidden bg-black text-white"
	>
		<slot name="sponsored-media" :playing="active && !isPlaybackBlocked && !state.commentsMenu.status">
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
			></ReelVideoPlayer>
			<div v-else-if="canPlayImmediately" class="absolute inset-0 bg-black">
				<img v-if="mediaItem.poster_url || mediaItem.thumbnail_url" v-bind:src="mediaItem.poster_url || mediaItem.thumbnail_url" alt="" decoding="async" class="size-full object-contain">
			</div>

			<div v-else class="absolute inset-0 bg-black inline-flex-center overflow-hidden">
				<img v-if="mediaItem.thumbnail_url || mediaItem.poster_url || mediaItem.lqip_base64" v-bind:src="mediaItem.thumbnail_url || mediaItem.poster_url || mediaItem.lqip_base64" alt="" class="absolute inset-0 size-full object-contain opacity-50">
				<div class="absolute inset-0 bg-black/35"></div>
				<div class="relative z-10 max-w-56 px-5 text-center">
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
			class="absolute inset-0 z-20 bg-black/75 backdrop-blur-xl flex flex-col px-8 py-8 text-white"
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

		<div class="pointer-events-none absolute inset-x-0 bottom-0 z-10 h-1/2 bg-gradient-to-t from-black/85 via-black/35 to-transparent"></div>

		<div v-if="!sponsoredAd" class="reel-mobile-caption absolute z-20">
			<div class="reel-caption-author flex max-w-full items-center gap-2">
				<RouterLink v-bind:to="{ name: 'profile_index', params: { id: postUser.username } }" class="inline-flex min-w-0 flex-1 items-center gap-2">
					<img v-bind:src="postUser.avatar_url" v-bind:alt="postUser.username" class="reel-caption-avatar shrink-0 rounded-full object-cover border border-white/30">
					<span class="min-w-0 truncate text-par-m font-bold text-white">
						{{ postUser.username }}
					</span>
					<VerificationBadge v-if="postUser.verified" size="xs"></VerificationBadge>
				</RouterLink>
				<FollowPillButton
					v-if="!postUser.is_auth_user && postUser.meta?.relationship?.follow?.can_follow"
					class="reel-follow-button shrink-0 !border-white/75 !bg-black/60 !text-white shadow-sm"
					buttonSize="sm"
					v-bind:followableId="postUser.id"
					v-bind:relationship="postUser.meta.relationship.follow"
				></FollowPillButton>
			</div>

			<div v-if="postContent" class="reel-caption-text text-par-s text-white/95 content-text line-clamp-3" v-html="$mdInline(postContent)"></div>
			<button v-if="postContent" type="button" class="reel-caption-toggle font-semibold underline focus-visible:outline"
				v-bind:class="{ 'reel-caption-toggle-short': postContent.length <= 60 }"
				v-bind:aria-expanded="captionExpanded" v-on:click.stop="captionExpanded = true">
				{{ $t('labels.reels_more_caption') }}
			</button>

		</div>

		<div class="reel-mobile-actions absolute z-20 flex flex-col items-center">
			<div class="inline-flex flex-col items-center gap-1 text-white">
				<ReactionActionButton
					ref="reactionButtonRef" class="reel-reaction-anchor"
					v-bind:active="hasHeartReaction"
					v-bind:selectedImageUrl="selectedReactionImageUrl"
					v-bind:iconClasses="'size-7'"
					v-bind:buttonClass="'outline-hidden inline-flex size-11 items-center justify-center rounded-full leading-zero text-white transition-transform duration-150 active:scale-90'"
					v-on:toggle="toggleDefaultReaction"
				>
					<template #picker>
						<div class="reel-reaction-picker absolute bottom-full z-40 mb-2" v-on:click.stop>
							<FeedReactionPopover
								v-bind:inline="true"
								v-on:add="addReaction"
								v-on:close="closeReactionPicker"
							></FeedReactionPopover>
						</div>
					</template>
				</ReactionActionButton>
				<ReactionPeopleTrigger :post-hash="postData.hash_id"><span class="reel-action-count font-semibold leading-none">{{ reactionCountLabel }}</span></ReactionPeopleTrigger>
				<span v-if="testReactionCount" class="reel-test-count max-w-16 text-center text-xs leading-tight">
					{{ $t('labels.test_reaction_count', { formatted: formatReelCount(testReactionCount) }, testReactionCount) }}
				</span>
			</div>

			<button type="button" v-on:click.stop="openComments" v-bind:aria-label="$t('labels.comments')" class="inline-flex flex-col items-center gap-1 text-white">
				<span class="inline-flex size-11 items-center justify-center leading-zero"><SvgIcon name="message-circle-02" type="line" classes="size-7"></SvgIcon></span>
				<span class="reel-action-count font-semibold leading-none">{{ formatReelCount(postData.comments_count) }}</span>
			</button>

			<button type="button" v-on:click.stop="sharePost" v-bind:aria-label="$t('labels.share_post')" class="inline-flex flex-col items-center gap-1 text-white">
				<span class="inline-flex size-11 items-center justify-center leading-zero"><SvgIcon name="share-06" type="line" classes="size-7"></SvgIcon></span>
				<span class="reel-action-count font-semibold leading-none">{{ formatReelCount(postData.shares_count) }}</span>
			</button>

			<button type="button" v-on:click.stop="bookmarkPost" v-bind:aria-label="$t('labels.bookmarks')" class="inline-flex flex-col items-center gap-1 text-white">
				<span class="inline-flex size-11 items-center justify-center leading-zero"><SvgIcon v-bind:name="postData.meta.activity.bookmarked ? 'bookmark-minus' : 'bookmark'" type="line" classes="size-7"></SvgIcon></span>
				<span class="reel-action-count font-semibold leading-none">{{ formatReelCount(postData.bookmarks_count) }}</span>
			</button>

			<ViewsCounter :enabled="postData.meta.post_engagement?.insights" :post-hash="postData.hash_id" :counter-value="formatReelCount(postData.views_count)" />
			<button v-if="!sponsoredAd" type="button" v-on:click.stop="state.mainMenu.open" v-bind:aria-label="$t('labels.more')" class="inline-flex size-11 items-center justify-center leading-zero text-white">
				<SvgIcon name="dots-horizontal" type="solid" classes="size-7"></SvgIcon>
			</button>
		</div>
	</section>

	<ActionSheet v-if="captionExpanded" v-on:close="captionExpanded = false">
		<div class="reel-caption-sheet flex min-h-0 flex-col px-4 pb-4">
			<div class="overflow-y-auto overscroll-contain break-words text-par-s leading-relaxed content-text" v-html="$mdInline(postContent)"></div>
			<button type="button" class="mt-3 min-h-11 shrink-0 font-semibold text-lab-pr" v-on:click="captionExpanded = false">{{ $t('labels.reels_less_caption') }}</button>
		</div>
	</ActionSheet>

	<PublicationShare
		v-if="state.shareMenu.status"
		v-bind:postLink="postLink"
		v-on:close="state.shareMenu.close"
	></PublicationShare>

	<PublicationComments
        :campaign="sponsoredAd"
		v-if="state.commentsMenu.status"
		v-bind:postData="postData"
		v-on:close="state.commentsMenu.close"
		v-on:created="recordSponsoredSocialEvent(sponsoredAd, 'reels', 'comment', postData.meta?.post_engagement?.mutations)"
	></PublicationComments>

	<ActionSheet v-if="state.mainMenu.status" v-on:close="state.mainMenu.close" v-bind:isMuted="true">
		<div v-on:click.stop="state.mainMenu.close" class="h-full overflow-y-auto">
			<div class="mb-4">
				<ActionSheetGroup>
					<RouterLink v-bind:to="{ name: 'publication_index', params: { hash_id: postData.hash_id }}">
						<ActionSheetItem v-bind:notLast="true" iconName="arrow-up-right" v-bind:textLabel="$t('dd.post.open_post')"></ActionSheetItem>
					</RouterLink>
					<ActionSheetItem v-on:click="copyLink" iconName="copy-06" v-bind:textLabel="$t('dd.post.copy_link')"></ActionSheetItem>
					<ActionSheetItem v-if="postContent" v-on:click="copyContent" iconName="type-01" v-bind:textLabel="$t('dd.copy_text')"></ActionSheetItem>
				</ActionSheetGroup>
			</div>
			<ActionSheetGroup>
				<ActionSheetItem
					v-on:click="markNotInterested"
					v-bind:loading="state.isApplyingFeedback"
					iconName="minus-circle"
					iconType="solid"
					v-bind:textLabel="$t('dd.post.not_interested')"
				></ActionSheetItem>
				<ActionSheetItem
					v-on:click="hideReel"
					v-bind:loading="state.isApplyingFeedback"
					v-bind:notLast="canReportPost"
					iconName="eye-off"
					v-bind:textLabel="$t('dd.post.hide_reel')"
				></ActionSheetItem>
				<ActionSheetItem v-if="canReportPost" v-on:click="reportPost" itemColor="text-red-900" iconName="annotation-alert" v-bind:textLabel="$t('dd.post.report_post')"></ActionSheetItem>
			</ActionSheetGroup>
		</div>
	</ActionSheet>
</template>

<script>
import ViewsCounter from '@/kernel/vue/components/general/counters/ViewsCounter.vue';
	import { computed, defineAsyncComponent, defineComponent, onMounted, onUnmounted, reactive, ref, watch } from 'vue';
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
	import { useMenu } from '@/kernel/vue/composables/menu/index.js';
	import { useExploreReelsStore } from '@M/store/explore/reels.store.js';
	import { reactionImageUrl } from '@/kernel/services/reactions/story-optimistic.js';

	import ReelVideoPlayer from '@M/components/reels/ReelVideoPlayer.vue';
	import SvgIcon from '@/kernel/vue/components/icons/SvgIcon.vue';
	import ReactionActionButton from '@/kernel/vue/components/reactions/ReactionActionButton.vue';
	import ReactionBurst from '@/kernel/vue/components/reactions/ReactionBurst.vue';
	import FeedReactionPopover from '@M/components/timeline/feed/parts/reactions/FeedReactionPopover.vue';
	import VerificationBadge from '@/kernel/vue/components/general/badges/VerificationBadge.vue';
	import FollowPillButton from '@M/components/inter-ui/buttons/follows/FollowPillButton.vue';
	import AdReelOverlay from '@/kernel/vue/components/ads/AdReelOverlay.vue';
	import ActionSheet from '@M/components/general/sheets/ActionSheet.vue';
	import ActionSheetItem from '@M/components/general/sheets/ActionSheetItem.vue';
	import ActionSheetGroup from '@M/components/general/sheets/ActionSheetGroup.vue';
	import PublicationComments from '@M/components/timeline/feed/parts/comments/PublicationComments.vue';

	const defaultReactionId = '2764-fe0f';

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
				shareMenu: useMenu(),
				commentsMenu: useMenu(),
				mainMenu: useMenu(),
				sensitiveRevealed: false,
				reactionBurst: {
					visible: false,
					key: 0,
					imageUrl: ''
				},
				isApplyingFeedback: false,
				isReacting: false
			});
			const reactionButtonRef = ref(null);
			const captionExpanded = ref(false);
			watch(() => props.active, (active) => {
				if(!active) captionExpanded.value = false;
			});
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

				state.mainMenu.close();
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

			const syncReactions = (updatedPost) => {
				if (Number(updatedPost?.engagement_version||0)>=Number(postData.value.engagement_version||0) && updatedPost?.hash_id === postData.value.hash_id && Array.isArray(updatedPost.relations?.reactions)) {
					postData.value.relations.reactions = updatedPost.relations.reactions;
				}
			};

			onMounted(() => colibriEventBus.on('timeline:post-updated', syncReactions));
			onUnmounted(() => {
				colibriEventBus.off('timeline:post-updated', syncReactions);
				if(reactionBurstTimeout) {
					clearTimeout(reactionBurstTimeout);
				}
			});

			return {
				captionExpanded,
				recordSponsoredSocialEvent: recordSponsoredSocialEvent,
				state: state,
				reactionButtonRef: reactionButtonRef,
				postData: postData,
				mediaItem: mediaItem,
				playbackHandoff: playbackHandoff,
				clearPlaybackHandoff: clearPlaybackHandoff,
				postUser: postUser,
				postLink: postLink,
				postContent: postContent,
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
				closeReactionPicker: () => {
					reactionButtonRef.value?.closePicker?.();
				},
				openComments: () => {
					state.commentsMenu.open();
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
				addReaction: addReaction,
				toggleDefaultReaction: () => addReaction(defaultReactionId),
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

					state.shareMenu.open();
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
							toastError(__t('toast.post.unbookmarked'));
						}

						colibriEventBus.emit('timeline:post-updated', postData.value);
					}).catch((error) => {
						if(error.response) {
							toastError(error.response.data.message);
						}
					});
				},
				copyLink: () => {
					try {
						navigator.clipboard.writeText(postLink.value).then(() => {
							toastSuccess(__t('toast.post.link_copied'));
						});
					} catch (error) {
						toastError(error);
					}
				},
				copyContent: () => {
					try {
						navigator.clipboard.writeText(postContent.value).then(() => {
							toastSuccess(__t('toast.post.content_copied'));
						});
					} catch (error) {
						toastError(error);
					}
				},
				reportPost: () => {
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
			FeedReactionPopover: FeedReactionPopover,
			VerificationBadge: VerificationBadge,
			AdReelOverlay: AdReelOverlay,
			ActionSheet: ActionSheet,
			ActionSheetItem: ActionSheetItem,
			ActionSheetGroup: ActionSheetGroup,
			PublicationComments: PublicationComments,
			PublicationShare: defineAsyncComponent(() => {
				return import('@M/components/timeline/feed/parts/share/PublicationShare.vue');
			})
		}
	});
</script>

<style scoped>
.reel-mobile-slide {
	container: reel / size;
}
.reel-mobile-caption {
	inset-inline-start: var(--reel-safe-left, 12px);
	inset-inline-end: calc(var(--reel-safe-right, 12px) + 72px);
	inset-block-end: 12px;
	max-block-size: max(0px, calc(100% - var(--reel-header-height, 48px) - 66px));
	overflow: hidden;
	text-shadow: 0 1px 4px #000;
}
.reel-caption-author {
	min-width: 0;
	margin-bottom: 6px;
}
.reel-caption-avatar { width: 36px; height: 36px; }
.reel-follow-button { max-width: 48%; min-height: 44px; padding-inline: 12px; }
.reel-caption-text { overflow-wrap: anywhere; line-height: 1.3; }
.reel-caption-toggle { min-height: 44px; font-size: clamp(12px, .875rem, 20px); }
.reel-caption-toggle-short { display: none; }
.reel-caption-sheet { max-height: min(68dvh, 480px); }
.reel-mobile-actions {
	inset-inline-end: var(--reel-safe-right, 12px);
	inset-block-end: 12px;
	width: 64px;
	gap: clamp(2px, 1.2cqh, 10px);
	text-shadow: 0 1px 4px #000;
}
.reel-mobile-actions > * { width: 100%; min-width: 0; }
.reel-mobile-actions :deep(button), .reel-mobile-actions > button > span:first-child {
	min-width: 44px;
	min-height: 44px;
}
.reel-mobile-actions :deep(.size-11) { width: 44px; height: 44px; }
.reel-mobile-actions :deep(.size-7) { width: 28px; height: 28px; }
.reel-action-count { font-size: clamp(12px, .75rem, 16px); white-space: nowrap; max-width: 100%; }
.reel-test-count { font-size: 10px; max-width: 64px; overflow-wrap: anywhere; }
.reel-reaction-picker {
	inset-inline-end: 0;
	width: min(340px, calc(100vw - var(--reel-safe-left, 12px) - var(--reel-safe-right, 12px)));
}
@container reel (max-height: 570px) {
	.reel-mobile-actions {
		flex-direction: row;
		justify-content: space-evenly;
		inset-inline-start: var(--reel-safe-left, 12px);
		inset-block-end: 4px;
		width: auto;
		height: 68px;
		gap: 0;
	}
	.reel-mobile-actions > * { flex: 1 1 0; min-width: 44px; width: auto; }
	.reel-mobile-actions > button:last-child { align-self: center; }
	.reel-mobile-actions .reel-test-count { display: none; }
	.reel-mobile-actions :deep(.reel-reaction-anchor) { position: static; }
	.reel-reaction-picker { inset-inline-start: 0; inset-inline-end: auto; }
	.reel-mobile-caption {
		inset-inline-end: var(--reel-safe-right, 12px);
		inset-block-end: 76px;
		max-block-size: max(0px, calc(100% - var(--reel-header-height, 48px) - 132px));
	}
	.reel-mobile-caption .line-clamp-3 { -webkit-line-clamp: 1; }
}
@container reel (max-height: 320px) {
	.reel-mobile-caption { display: flex; align-items: center; gap: 4px; }
	.reel-caption-author { flex: 1; margin: 0; }
	.reel-caption-avatar { display: none; }
	.reel-caption-text { display: none; }
	.reel-caption-toggle { display: block; flex: 0 0 auto; max-width: 32%; line-height: 1.1; }
}
</style>
