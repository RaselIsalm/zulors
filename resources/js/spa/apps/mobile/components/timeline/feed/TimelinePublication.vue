<template>
    <div :data-post-id="postData.id" :data-post-share-count="postData.shares_count.raw" :data-post-comment-count="postData.comments_count.raw" v-show="!postData.meta.engagement_unavailable" :data-post-surface="campaignTracking?.placement || sponsoredAdData?.placement || source" ref="publicationRootRef" :class="actionsOnly ? '' : 'min-h-40 border-b border-b-bord-tr'" class="base-publication select-none [-webkit-user-select:none] [-webkit-touch-callout:none]" v-longpress="openContextMenu">
        <div :class="actionsOnly ? 'pt-1' : 'pt-4'" class="max-w-full">
            <div v-if="!actionsOnly" v-bind:class="sponsoredAdData ? 'overflow-visible' : 'overflow-hidden'" class="relative z-20 mb-2 flex items-center gap-2 px-4">
                <div class="flex min-w-0 items-center gap-3">
					<div class="min-w-0">
						<PublicationHeader v-bind:postData="postData" v-bind:sponsored="Boolean(sponsoredAdData)"></PublicationHeader>
					</div>
					<FollowPillButton
						v-if="!sponsoredAdData && !postData.relations.user.is_auth_user && postData.relations.user.meta?.relationship?.follow?.can_follow"
						class="max-w-[48%] shrink-0 !px-3"
						buttonSize="sm"
						v-bind:followableId="postData.relations.user.id"
						v-bind:relationship="postData.relations.user.meta.relationship.follow"
					></FollowPillButton>
                </div>
                <div class="ms-auto shrink-0">
                    <AdDisclosureMenu v-if="sponsoredAdData" v-bind:adData="sponsoredAdData" placement="feed" v-on:hide="$emit('hide-ad')"></AdDisclosureMenu>
                    <div v-else class="relative leading-none">
                        <div class="opacity-30 hover:opacity-100">
                            <DropdownButton v-bind:aria-label="$t('labels.more')" v-on:click.stop="state.mainMenu.open"></DropdownButton>
                        </div>
                    </div>
                </div>
            </div>
            <div class="max-w-full">
                <template v-if="!actionsOnly">
                    <slot name="sponsored-content">
                        <template v-if="postHasContent">
                            <div class="overflow-hidden mb-4 px-4">
                                <PublicationText v-bind:postContent="postContent"></PublicationText>
                            </div>
                        </template>
                        <div v-bind:class="sponsoredAdData ? 'mb-0' : 'mb-2'" v-if="PostTypeUtils.isMedia(postData.type)">
                            <template v-if="PostTypeUtils.isImage(postData.type)">
                                <div v-on:click="lightboxImages" class="cursor-pointer">
                                    <PublicationImage v-bind:isSensitive="isSensitive" v-bind:isPriority="position === 1" v-bind:key="postData.hash_id" v-bind:postMedia="postMedia" v-bind:sponsoredFeed="Boolean(sponsoredAdData)" v-on:select="lightboxImages"></PublicationImage>
                                </div>
                            </template>
                            <template v-if="PostTypeUtils.isGif(postData.type)">
                                <PublicationGif v-bind:postMedia="postMedia" v-bind:sponsoredFeed="Boolean(sponsoredAdData)"></PublicationGif>
                            </template>
                            <template v-else-if="PostTypeUtils.isVideo(postData.type)">
                                <PublicationVideo
                                    v-bind:postMedia="postMedia"
                                    v-bind:sponsoredFeed="Boolean(sponsoredAdData)"
                                    v-bind:isPriority="position === 1"
                                    v-bind:openReelsOnTap="true"
                                v-on:playback-visible="prepareReelsEntry"
                                    v-on:open-reels="openReelsViewer"></PublicationVideo>
                            </template>
                            <template v-else-if="PostTypeUtils.isAudio(postData.type)">
                                <PublicationAudio v-bind:postMedia="postMedia" v-bind:key="postData.id"></PublicationAudio>
                            </template>
                            <template v-else-if="PostTypeUtils.isDocument(postData.type)">
                                <PublicationDocument v-bind:postMedia="postMedia"></PublicationDocument>
                            </template>
                        </div>
                        <div class="overflow-hidden mb-4" v-else-if="PostTypeUtils.isPoll(postData.type)">
                            <PublicationPoll v-bind:postPoll="postPoll"></PublicationPoll>
                        </div>
                        <div v-else-if="postLinkSnapshot" class="overflow-hidden mb-2 px-4">
                            <a v-bind:href="postLinkSnapshot.url" target="_blank">
                                <LinkSnapshot v-bind:linkSnapshot="postLinkSnapshot"></LinkSnapshot>
                            </a>
                        </div>
                        <div v-else-if="postData.meta.is_quoting" class="overflow-hidden mb-2 px-4">
                            <PublicationQuote v-if="quotedPost" v-bind:quotedPost="quotedPost" v-bind:key="postData.id"></PublicationQuote>
                            <PublicationQuotePlaceholder v-else></PublicationQuotePlaceholder>
                        </div>
                    </slot>
                </template>
                <slot name="sponsored-cta"></slot>
                <div class="px-4" v-if="postReactions.length">
                    <ReactionsViewer v-bind:postHash="postData.hash_id" v-on:add="addReaction" v-on:more="openReactions" v-bind:reactions="postReactions"></ReactionsViewer>
                </div>
                <div class="pr-4 pl-3 mb-3">
                    <div class="flex items-center gap-1.5">
                        <div class="shrink-0 relative leading-zero">
                            <PrimaryIconButton v-on:click.stop="openReactions" v-longpress:350="openReactions" v-bind:disabled="isPendingPost" buttonColor="text-lab-pr2" iconSize="6" iconName="heart-rounded" :aria-label="$t('dd.add_reaction')" iconType="line"></PrimaryIconButton>
                            <FeedReactionPopover
                                v-if="state.reactionMenu.status"
                                v-on:add="addReaction"
                                v-on:close="state.reactionMenu.close"
                            ></FeedReactionPopover>
                        </div>
                        <div class="shrink-0 leading-zero relative">
                            <PrimaryIconButton v-on:click.stop="sharePost" v-bind:disabled="isPendingPost" buttonColor="text-lab-pr2" iconSize="6" iconName="share-06" :aria-label="$t('labels.share_post')" iconType="line"></PrimaryIconButton>
                            <span v-if="postData.shares_count.raw" class="text-par-s text-lab-sc">{{ postData.shares_count.formatted }}</span>
                        </div>
                        <div class="shrink-0 leading-zero relative">
                            <div class="inline-flex items-center">
                                <PrimaryIconButton 
                                    v-on:click.stop="openComments"
                                    v-bind:disabled="isPendingPost"
                                    buttonColor="text-lab-pr2"
                                    iconSize="6"
                                    iconName="message-circle-02" :aria-label="$t('labels.comments')"
                                iconType="line"></PrimaryIconButton>

                                <span v-if="postData.comments_count.raw" class="text-lab-pr2 text-sm font-medium">
                                    {{ postData.comments_count.formatted }}
                                </span>
                            </div>
                        </div>
                        <div class="shrink-0 ml-auto">
                            <ViewsCounter :enabled="postData.meta.post_engagement?.insights" :post-hash="postData.hash_id" v-bind:counterValue="postData.views_count.formatted"></ViewsCounter>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <LongPressContextMenu
        v-if="! isPendingPost"
        v-bind:open="state.contextMenu.status"
        v-bind:anchor="state.contextMenu.anchor"
        v-bind:actions="postContextActions"
        v-on:close="state.contextMenu.close"
        v-on:action="handleContextAction"
        v-on:reaction="addReaction"
        v-on:more="openReactions"
    ></LongPressContextMenu>
    

    <PublicationShare v-if="state.shareMenu.status"
        v-bind:postLink="postLink"
        v-on:close="state.shareMenu.close"></PublicationShare>

    <PublicationComments :campaign="campaignTracking || sponsoredAdData" v-bind:postData="postData" v-if="state.commentsMenu.status" v-on:close="state.commentsMenu.close" v-on:created="recordSponsoredSocialEvent(campaignTracking || sponsoredAdData, campaignTracking?.placement || sponsoredAdData?.placement || 'feed', 'comment', postData.meta?.post_engagement?.mutations)"></PublicationComments>

    <ActionSheet v-if="state.mainMenu.status" v-on:close="state.mainMenu.close" v-bind:isMuted="true">
        <div v-on:click.stop="state.mainMenu.close" class="h-full overflow-y-auto">
            <div v-if="! isPendingPost" class="mb-4">
                <ActionSheetReactions v-on:add="addReaction" v-on:more="openReactions"></ActionSheetReactions>
            </div>

            <div class="mb-4">
                <ActionSheetGroup>
                    <ActionSheetItem
                        v-if="! isPendingPost"
                        v-on:click="state.reactionMenu.open"
                        iconName="heart-rounded"
                    v-bind:textLabel="$t('dd.add_reaction')"></ActionSheetItem>
        
                    <RouterLink v-if="! isOptimisticPost" v-bind:to="{ name: 'publication_index', params: { hash_id: postData.hash_id }}">
                        <ActionSheetItem v-bind:notLast="true" iconName="arrow-up-right" v-bind:textLabel="$t('dd.post.open_post')"></ActionSheetItem>
                    </RouterLink>
            
                    <ActionSheetItem
                        v-if="! isPendingPost"
                        v-on:click="bookmarkPost"
                        v-bind:iconName="postData.meta.activity.bookmarked ? 'bookmark-minus' : 'bookmark'"
                    v-bind:textLabel="postData.meta.activity.bookmarked ? $t('dd.post.unbookmark') : $t('dd.post.bookmark')"></ActionSheetItem>
                </ActionSheetGroup>
            </div>
            <div class="mb-4">
                <ActionSheetGroup>
                    <ActionSheetItem v-if="! isPendingPost" v-on:click="sharePost" iconName="share-06" v-bind:textLabel="$t('dd.post.share')"></ActionSheetItem>
                    <ActionSheetItem v-if="! isOptimisticPost" v-on:click="copyLink" iconName="copy-06" v-bind:textLabel="$t('dd.post.copy_link')"></ActionSheetItem>
                    <ActionSheetItem
                        v-if="postHasContent"
                        v-on:click="copyContent"
                        iconName="type-01"
                    v-bind:textLabel="$t('dd.copy_text')"></ActionSheetItem>
                </ActionSheetGroup>
            </div>
	            <ActionSheetGroup>
	                <template v-if="canEditPost">
	                    <ActionSheetItem v-on:click="editPost" iconName="pencil-02" v-bind:textLabel="$t('dd.post.edit_post')"></ActionSheetItem>
	                </template>
	                <template v-if="canDeletePost">
	                    <ActionSheetItem v-on:click="$emit('delete', postData)" itemColor="text-red-900" iconName="trash-04" v-bind:textLabel="$t('dd.post.delete_post')"></ActionSheetItem>
	                </template>
                <template v-if="canReportPost">
                    <ActionSheetItem v-on:click="reportPost" itemColor="text-red-900" iconName="annotation-alert" v-bind:textLabel="$t('dd.post.report_post')"></ActionSheetItem>
                </template>
            </ActionSheetGroup>
        </div>
    </ActionSheet>
</template>

<script>
    import { defineComponent, defineAsyncComponent, reactive, computed, ref } from 'vue';
    import { useRouter } from 'vue-router';
    import { PostTypeUtils } from '@/kernel/enums/post/post.type.js';
    import { PostStatusUtils } from '@/kernel/enums/post/post.status.js';
    import { colibriEventBus } from '@/kernel/events/bus/index.js';
    import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
    import { recordSponsoredSocialEvent } from '@/kernel/services/ads/sponsored-social.js';
    import { colibriTranslator } from '@/kernel/services/translator/index.js';
    import { acceptPostMutationResponse, publishPostEngagement, usePostEngagementSync } from '@/kernel/vue/composables/post-engagement/index.js';
    import { applyOptimisticReaction } from '@/kernel/services/reactions/optimistic.js';
    import { useLightboxStore } from '@M/store/lightbox/lightbox.store.js';
    import { useMenu } from '@/kernel/vue/composables/menu/index.js';
    import { useFeedPostTelemetry } from '@/kernel/vue/composables/feed-telemetry/index.js';

	// Mobile components
	import PublicationHeader from '@M/components/timeline/feed/parts/PublicationHeader.vue';
	import FollowPillButton from '@M/components/inter-ui/buttons/follows/FollowPillButton.vue';
    import AdDisclosureMenu from '@/kernel/vue/components/ads/AdDisclosureMenu.vue';
    import PublicationText from '@M/components/timeline/feed/parts/text/PublicationText.vue';
    import PublicationImage from '@M/components/timeline/feed/parts/media/PublicationImage.vue';
    import PublicationVideo from '@M/components/timeline/feed/parts/media/PublicationVideo.vue';
    const PublicationGif = defineAsyncComponent(() => import('@M/components/timeline/feed/parts/media/PublicationGif.vue'));
    const PublicationDocument = defineAsyncComponent(() => import('@M/components/timeline/feed/parts/media/PublicationDocument.vue'));
    const PublicationPoll = defineAsyncComponent(() => import('@M/components/timeline/feed/parts/poll/PublicationPoll.vue'));
    import DropdownButton from '@M/components/general/dropdowns/DropdownButton.vue';
    import LinkSnapshot from '@M/components/media/links/LinkSnapshot.vue';
    import PrimaryIconButton from '@M/components/inter-ui/buttons/PrimaryIconButton.vue';
    import ViewsCounter from '@/kernel/vue/components/general/counters/ViewsCounter.vue';
    const ActionSheet = defineAsyncComponent(() => import('@M/components/general/sheets/ActionSheet.vue'));
    const ActionSheetItem = defineAsyncComponent(() => import('@M/components/general/sheets/ActionSheetItem.vue'));
    const ActionSheetGroup = defineAsyncComponent(() => import('@M/components/general/sheets/ActionSheetGroup.vue'));
    const ActionSheetReactions = defineAsyncComponent(() => import('@M/components/general/sheets/ActionSheetReactions.vue'));
    const LongPressContextMenu = defineAsyncComponent(() => import('@M/components/general/sheets/LongPressContextMenu.vue'));
    const PublicationComments = defineAsyncComponent(() => import('@M/components/timeline/feed/parts/comments/PublicationComments.vue'));


    // This component is used to display a publication in the timeline feed.
    // It is used in the BookmarksPostsPage component.
    // Changes to this component will affect the timeline feed and the bookmarks page.

    export default defineComponent({
        emits: ['delete', 'hide-ad'],
        props: {
            postData: {
                type: Object,
                default: {}
            },
            feedSessionId: {
                type: String,
                default: ''
            },
            feedType: {
                type: String,
                default: 'for_you'
            },
            actionsOnly: Boolean,
            sponsoredAdData: { type: Object, default: null },
            campaignTracking: { type: Object, default: null },
            sponsoredAdId: {
                type: Number,
                default: 0
            },
            position: {
                type: Number,
                default: 0
            },
            source: {
                type: String,
                default: 'timeline'
            },
            refreshReason: {
                type: String,
                default: ''
            }
        },
        setup: function(props, context) {
            const router = useRouter();
            const lightboxStore = useLightboxStore();
            const getReelsStore = () => import('@M/store/explore/reels.store.js').then(module => module.useExploreReelsStore());
            const publicationRootRef = ref(null);

            const state = reactive({
                shareMenu: useMenu(),
                commentsMenu: useMenu(),
                reactionMenu: useMenu(),
                mainMenu: useMenu(),
                contextMenu: { ...useMenu(), anchor: null }
            });
            
            const postData = computed(() => {
                return props.postData;
            });
            usePostEngagementSync(postData);

            useFeedPostTelemetry({
                targetRef: publicationRootRef,
                postData: postData,
                recordSponsoredSocialEvent: recordSponsoredSocialEvent,
                feedSessionId: computed(() => props.feedSessionId),
                feedType: computed(() => props.feedType),
                position: computed(() => props.position),
                source: computed(() => props.source),
                refreshReason: computed(() => props.refreshReason)
            });

            const postLink = computed(() => {
                return base_url(`publication/${postData.value.hash_id}`);
            });

            const isOptimisticPost = computed(() => {
                return Boolean(postData.value.meta?.is_optimistic);
            });

            const isPendingPost = computed(() => {
                return isOptimisticPost.value || ! PostStatusUtils.isActive(postData.value.status || 'active');
            });

            const postContent = computed(() => {
                return postData.value.content;
            });
            const postHasContent = computed(() => Boolean(postData.value.content?.length));
            const canDeletePost = computed(() => postData.value.meta.permissions.can_delete);
            const canEditPost = computed(() => postData.value.meta.permissions.can_edit && ! isOptimisticPost.value);
            const canReportPost = computed(() => postData.value.meta.permissions.can_report);

            const openContextMenu = () => {
                if (! isPendingPost.value) {
                    state.contextMenu.anchor = publicationRootRef.value?.getBoundingClientRect?.() || null;
                    state.contextMenu.open();
                }
            };

            const handleContextAction = (key) => {
                state.contextMenu.close();
                switch (key) {
                    case 'open': return router.push({ name: 'publication_index', params: { hash_id: postData.value.hash_id } });
                    case 'bookmark': return bookmarkPost();
                    case 'share': return sharePost();
                    case 'copy-link': return copyLink();
                    case 'copy': return copyContent();
                    case 'edit': return editPost();
                    case 'delete': return context.emit('delete', postData.value);
                    case 'report': return reportPost();
                }
            };

            return {
                postContent: postContent,
                openContextMenu: openContextMenu,
                handleContextAction: handleContextAction,
                postContextActions: computed(() => [
                    { key: 'open', iconName: 'arrow-up-right', textLabel: __t('dd.post.open_post') },
                    { key: 'bookmark', iconName: postData.value.meta.activity.bookmarked ? 'bookmark-minus' : 'bookmark', textLabel: postData.value.meta.activity.bookmarked ? __t('dd.post.unbookmark') : __t('dd.post.bookmark') },
                    { key: 'share', iconName: 'share-06', textLabel: __t('dd.post.share') },
                    { key: 'copy-link', iconName: 'copy-06', textLabel: __t('dd.post.copy_link') },
                    ...(postHasContent.value ? [{ key: 'copy', iconName: 'type-01', textLabel: __t('dd.copy_text') }] : []),
                    ...(canEditPost.value ? [{ key: 'edit', iconName: 'pencil-02', textLabel: __t('dd.post.edit_post') }] : []),
                    ...(canReportPost.value ? [{ key: 'report', iconName: 'annotation-alert', textLabel: __t('dd.post.report_post') }] : []),
                    ...(canDeletePost.value ? [{ key: 'delete', iconName: 'trash-04', itemColor: 'text-red-900', textLabel: __t('dd.post.delete_post'), destructive: true }] : [])
                ]),
                PostTypeUtils: PostTypeUtils,
                postData: postData,
                publicationRootRef: publicationRootRef,
                state: state,
                isPendingPost: isPendingPost,
                isOptimisticPost: isOptimisticPost,
                postHasContent: postHasContent,
				postLink: postLink,
                quotedPost: computed(() => {
                    return postData.value.relations.quoted_post;
                }),
                postMedia: computed(() => {
                    return postData.value.relations.media;
                }),
                postPoll: computed(() => {
                    return postData.value.relations.poll;
                }),
                isSensitive: computed(() => {
                    return postData.value.meta.is_sensitive;
                }),
                postLinkSnapshot: computed(() => {
                    return postData.value.relations.link_snapshot;
                }),
                postReactions: computed(() => {
                    return postData.value.relations.reactions;
                }),
                canDeletePost: canDeletePost,
                canEditPost: canEditPost,
                canReportPost: canReportPost,
                editPost: () => {
                    if(isOptimisticPost.value) {
                        return false;
                    }

                    colibriEventBus.emit('post-editor:open', {
                        editPost: postData.value
                    });
                },
                addReaction: (reactionId) => {
                    if(isPendingPost.value) {
                        return false;
                    }

                    state.reactionMenu.close();

                    const rollbackReaction = applyOptimisticReaction(postData.value, reactionId);
                    colibriEventBus.emit('timeline:post-updated', postData.value);

                    colibriAPI().userTimeline().postMutation(postData.value.meta.post_engagement?.mutations).withCampaign(props.campaignTracking || props.sponsoredAdData).with({
                        unified_id: reactionId,
                        post_id: postData.value.id
                    }).sendTo('post/reaction/add').then((response) => {
                        if (!acceptPostMutationResponse(postData.value,response)) return;
                        postData.value.relations.reactions = response.data.data;
                        publishPostEngagement(postData.value, { reactions: response.data.data });
                    if(response.data.data?.some?.(item => item.has_reacted)) recordSponsoredSocialEvent(props.campaignTracking || props.sponsoredAdData, props.campaignTracking?.placement || props.sponsoredAdData?.placement || 'feed', 'like', postData.value.meta?.post_engagement?.mutations);
                        colibriEventBus.emit('timeline:post-updated', postData.value);
                    }).catch((error) => {
                        rollbackReaction();
                        colibriEventBus.emit('timeline:post-updated', postData.value);

                        if (error.response) {
                            toastError(error.response.data.message);
                        }
                    });
                },
                lightboxImages: () => {
                    lightboxStore.add({
                        albumName: `${postData.value.relations.user.name} ${postData.value.relations.user.caption}`,
                        date: postData.value.date.iso,
                        images: postData.value.relations.media.map((item) => {
                            return item.source_url;
                        })
                    });
                },
                reportPost: () => {
                    colibriEventBus.emit('report:open', {
                        type: 'post',
                        reportableId: postData.value.id
                    });
                },
                sharePost: () => {
                    if(isPendingPost.value) {
                        return false;
                    }

                    colibriAPI().userTimeline().postMutation(postData.value.meta.post_engagement?.mutations).withCampaign(props.campaignTracking || props.sponsoredAdData).with({
                        id: postData.value.id
                    }).sendTo('post/share/add').then((response) => {
                        if (!acceptPostMutationResponse(postData.value,response)) return;
                        postData.value.shares_count = response.data.data.shares_count;
                        publishPostEngagement(postData.value, { shares_count: response.data.data.shares_count });
                        recordSponsoredSocialEvent(props.campaignTracking || props.sponsoredAdData, props.campaignTracking?.placement || props.sponsoredAdData?.placement || 'feed', 'share', postData.value.meta?.post_engagement?.mutations);
                    }).catch((error) => {
                        if (error.response) {
                            toastError(error.response.data.message);
                        }
                    });

                    state.shareMenu.open();
                },
                bookmarkPost: () => {
                    if(isPendingPost.value) {
                        return false;
                    }

                    colibriAPI().userTimeline().postMutation(postData.value.meta.post_engagement?.mutations).withCampaign(props.campaignTracking || props.sponsoredAdData).with({
                        id: postData.value.id
                    }).sendTo('post/bookmarks/add').then((response) => {
                        if (!acceptPostMutationResponse(postData.value,response)) return;
                        publishPostEngagement(postData.value, { bookmarked: response.data.data.bookmarked, bookmarks_count: response.data.data.bookmarks_count });
                        if(response.data.data.bookmarked) recordSponsoredSocialEvent(props.campaignTracking || props.sponsoredAdData, props.campaignTracking?.placement || props.sponsoredAdData?.placement || 'feed', 'save', postData.value.meta?.post_engagement?.mutations);

                        if(response.data.data.bookmarked) {
                            toastSuccess(__t('toast.post.bookmarked'));
                        }
                        else {
                            toastError(__t('toast.post.unbookmarked'));
                        }
                    }).catch((error) => {
                        if (error.response) {
                            toastError(error.response.data.message);
                        }
                    });
                },
                openReactions: () => {
                    if(! isPendingPost.value) {
                        state.contextMenu.close();
                        state.mainMenu.close();
                        state.reactionMenu.open();
                    }
                },
                openComments: () => {
                    if(! isPendingPost.value) {
                        state.commentsMenu.open();
                    }
                },
				prepareReelsEntry: () => {
                    if(props.source === 'home' && !props.sponsoredAdId && !props.sponsoredAdData && postData.value?.hash_id) {
                        getReelsStore().then(store => store.prepareHomeEntry(postData.value.hash_id)).catch(() => {});
                    }
                },
                openReelsViewer: async (playbackState = {}) => {
                    if(isOptimisticPost.value || ! postData.value.hash_id) {
                        return false;
                    }

                    if(! props.sponsoredAdId) {
						const reelsStore = await getReelsStore();
                        reelsStore.primeWithPost(postData.value, { ...playbackState, fromHome: props.source === 'home' });
                    }

                    router.push({
                        name: 'explore_reels',
                        params: {
                            hash_id: postData.value.hash_id
                        },
                        query: props.sponsoredAdId ? { ad_id: String(props.sponsoredAdId) } : {}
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
                }
            }
        },
        components: {
			PublicationHeader: PublicationHeader,
			FollowPillButton: FollowPillButton,
            AdDisclosureMenu: AdDisclosureMenu,
            PublicationText: PublicationText,
            PublicationImage: PublicationImage,
            PublicationVideo: PublicationVideo,
            PublicationGif: PublicationGif,
            PublicationDocument: PublicationDocument,
            ActionSheetReactions: ActionSheetReactions,
            LongPressContextMenu: LongPressContextMenu,
            PublicationPoll: PublicationPoll,
            DropdownButton: DropdownButton,
            LinkSnapshot: LinkSnapshot,
            PrimaryIconButton: PrimaryIconButton,
            ViewsCounter: ViewsCounter,
            ActionSheet: ActionSheet,
            ActionSheetItem: ActionSheetItem,
            ActionSheetGroup: ActionSheetGroup,
            PublicationComments: PublicationComments,
            ReactionsViewer: defineAsyncComponent(() => {
                return import('@/kernel/vue/components/reactions/ReactionsViewer.vue');
            }),
            PublicationShare: defineAsyncComponent(() => {
				return import('@M/components/timeline/feed/parts/share/PublicationShare.vue');
			}),
				FeedReactionPopover: defineAsyncComponent(() => {
					return import('@M/components/timeline/feed/parts/reactions/FeedReactionPopover.vue');
			}),
            PublicationAudio: defineAsyncComponent(() => {
				return import('@M/components/timeline/feed/parts/media/PublicationAudio.vue');
			}),
            PublicationQuote: defineAsyncComponent(() => {
                return import('@M/components/timeline/feed/parts/quote/PublicationQuote.vue');
            }),
            PublicationQuotePlaceholder: defineAsyncComponent(() => {
                return import('@M/components/timeline/feed/parts/quote/PublicationQuotePlaceholder.vue');
            }),
		}
    });
</script>
