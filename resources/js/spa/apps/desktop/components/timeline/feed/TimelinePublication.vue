<template>
    <div :data-post-id="postData.id" :data-post-share-count="postData.shares_count.raw" :data-post-comment-count="postData.comments_count.raw" v-show="!postData.meta.engagement_unavailable" :data-post-surface="campaignTracking?.placement || sponsoredAdData?.placement || source" ref="publicationRootRef" class="relative border-b border-b-bord-tr last:border-none">
        <div v-if="!actionsOnly" class="absolute overflow-hidden top-4 left-4">
            <AvatarSmall v-bind:avatarSrc="postData.relations.user.avatar_url" ></AvatarSmall>
        </div>
        <div :class="actionsOnly ? 'px-2 pt-1' : 'px-4 pt-4'" class="max-w-full">
            <div :class="{ 'ml-small-avatar pl-2': !actionsOnly }">
                <div v-if="!actionsOnly" class="mb-1 flex items-center gap-3">
                    <div class="flex min-w-0 items-center gap-3">
                        <div class="min-w-0 leading-4">
                            <RouterLink v-bind:to="{ name: 'profile_index', params: { id: postData.relations.user.username } }" class="flex min-w-0 items-center gap-1 cursor-pointer">
                                <h3 class="flex min-w-0 shrink-0 max-w-[65%] items-center gap-1 text-par-m text-lab-pr2">
                                    <span class="min-w-0 truncate font-semibold">{{ postData.relations.user.name }}</span>
                                    <VerificationBadge v-if="postData.relations.user.verified" class="shrink-0"></VerificationBadge>
                                    <span v-if="postData.meta.is_ai_generated" v-bind:title="$t('labels.ai_generated')" class="size-icon-x-small shrink-0 text-amber-500">
                                        <SvgIcon name="ai-icon"></SvgIcon>
                                    </span>
                                </h3>
                                <span class="min-w-0 text-par-n text-lab-sc truncate">
                                    {{ sponsoredAdData ? 'Ad' : `${postUserCaption} · ${postData.date.time_ago}` }}
                                    <template v-if="postData.meta.is_edited">
                                        · {{ $t('labels.edited') }}
                                    </template>
                                </span>
                                <span v-if="isPinned" class="size-icon-x-small shrink-0 text-brand-900 ms-1">
                                    <SvgIcon name="pin-02"></SvgIcon>
                                </span>
                            </RouterLink>
                        </div>
                        <FollowPillButton
                            v-if="!sponsoredAdData && !postData.relations.user.is_auth_user && postData.relations.user.meta?.relationship?.follow?.can_follow"
                            class="max-w-[48%] shrink-0 break-words"
                            buttonSize="md"
                            v-bind:followableId="postData.relations.user.id"
                            v-bind:relationship="postData.relations.user.meta.relationship.follow"
                        ></FollowPillButton>
                    </div>
                    <div class="ms-auto shrink-0">
                        <AdDisclosureMenu v-if="sponsoredAdData" v-bind:adData="sponsoredAdData" placement="feed" v-on:hide="$emit('hide-ad')"></AdDisclosureMenu>
                        <div v-else class="relative leading-none">
                            <div class="opacity-30 hover:opacity-100">
                                <DropdownButton v-bind:aria-label="$t('labels.more')" v-bind:aria-expanded="state.isMenuOpen" v-on:click.stop="toggleMenu"></DropdownButton>
                            </div>

                            <div class="absolute top-full right-0 z-50" v-if="state.isMenuOpen">
                                <DropdownMenu v-outside-click="toggleMenu" v-on:click="toggleMenu">
                                    <DropdownReactions v-on:add="addReaction" v-on:more="openReactionsPicker"></DropdownReactions>
                                    <DropdownMenuItem v-on:click="openReactionsPicker" iconName="heart-rounded" v-bind:textLabel="$t('dd.add_reaction')"></DropdownMenuItem>

                                    <template v-if="postHasContent && isTranslatable">
                                        <DropdownMenuItem
                                            v-if="state.isTranslated"
                                            v-on:click="cancelTranslation"
                                            iconName="translate-01"
                                        v-bind:textLabel="$t('labels.show_untranslated')"></DropdownMenuItem>

                                        <DropdownMenuItem
                                            v-else
                                            v-on:click="translate"
                                            iconName="translate-01"
                                        v-bind:textLabel="$t('dd.translate')"></DropdownMenuItem>
                                    </template>
                                    <Border/>
                                    <template v-if="! isOnPostPage">
                                        <RouterLink v-bind:to="{ name: 'publication_index', params: { hash_id: postData.hash_id }}">
                                            <DropdownMenuItem iconName="arrow-up-right" v-bind:textLabel="$t('dd.post.open_post')"></DropdownMenuItem>
                                        </RouterLink>
                                    </template>

                                    <DropdownMenuItem v-on:click="quotePost" iconName="pencil-line" v-bind:textLabel="$t('dd.post.quote_post')"></DropdownMenuItem>
                                    <DropdownMenuItem v-if="canEditPost" v-on:click="editPost" iconName="pencil-02" v-bind:textLabel="$t('dd.post.edit_post')"></DropdownMenuItem>
                                    <DropdownMenuItem v-on:click="mentionAuthor" iconName="at-sign" v-bind:textLabel="$t('dd.post.mention_author', { name: `@${postData.relations.user.name}`})"></DropdownMenuItem>
                                    <Border/>
                                    <DropdownMenuItem
                                        v-on:click="bookmarkPost"
                                        v-bind:iconName="postData.meta.activity.bookmarked ? 'bookmark-minus' : 'bookmark'"
                                    v-bind:textLabel="postData.meta.activity.bookmarked ? $t('dd.post.unbookmark') : $t('dd.post.bookmark')"></DropdownMenuItem>

                                    <DropdownMenuItem v-on:click="sharePost" iconName="share-06" v-bind:textLabel="$t('dd.post.share')"></DropdownMenuItem>
                                    <DropdownMenuItem v-on:click="copyLink" iconName="copy-06" v-bind:textLabel="$t('dd.post.copy_link')"></DropdownMenuItem>
                                    <DropdownMenuItem v-if="postHasContent" v-on:click="copyContent" iconName="type-01" v-bind:textLabel="$t('dd.copy_text')"></DropdownMenuItem>
                                    <Border/>
                                    <DropdownMenuItem v-if="canReportPost" v-on:click="reportPost" itemColor="text-red-900" iconName="annotation-alert" v-bind:textLabel="$t('dd.post.report_post')"></DropdownMenuItem>
                                    <template v-if="canDeletePost">
                                        <DropdownMenuItem v-on:click="$emit('delete', postData)" itemColor="text-red-900" iconName="trash-04" v-bind:textLabel="$t('dd.post.delete_post')"></DropdownMenuItem>
                                    </template>
                                </DropdownMenu>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="max-w-full">
                    <template v-if="!actionsOnly">
                        <slot name="sponsored-content">
                            <template v-if="postHasContent">
                                <div class="overflow-hidden mb-4">
                                    <div v-if="postData.meta.is_translatable" class="leading-none mb-1">
                                        <TextTranslateButton
                                            v-if="state.isTranslated"
                                            v-on:click="cancelTranslation"
                                        v-bind:buttonText="$t('labels.show_untranslated')"></TextTranslateButton>

                                        <TextTranslateButton
                                            v-else
                                            v-on:click="translate"
                                        v-bind:buttonText="state.isTranslating ? $t('labels.translating') : $t('labels.translate_to', { language_name: userLocaleName })"></TextTranslateButton>
                                    </div>
                                    <PublicationText v-bind:postContent="postContent"></PublicationText>

                                    <div v-if="state.isTranslated" class="mt-2">
                                <TranslationService></TranslationService>
                            </div>
                                </div>
                            </template>
                            <div v-bind:class="sponsoredAdData ? '-mx-4 overflow-hidden' : 'mb-2 overflow-hidden'" v-if="postHasMedia">
                                <template v-if="PostTypeUtils.isImage(postData.type)">
                                    <div v-on:click="lightboxImages" class="block cursor-pointer overflow-hidden" v-bind:class="{ 'rounded-2xl border border-bord-card': !sponsoredAdData }">
                                        <PublicationImage v-bind:key="postData.hash_id" v-bind:isSensitive="isSensitive" v-bind:isPriority="position === 1" v-bind:postMedia="postMedia" v-bind:sponsoredFeed="Boolean(sponsoredAdData)" v-on:select="lightboxImages"></PublicationImage>
                                    </div>
                                </template>
                                <template v-if="PostTypeUtils.isGif(postData.type)">
                                    <PublicationGif v-on:click="lightboxImages" v-bind:postMedia="postMedia" v-bind:sponsoredFeed="Boolean(sponsoredAdData)"></PublicationGif>
                                </template>
                                <template v-else-if="PostTypeUtils.isVideo(postData.type)">
                                    <PublicationVideo
                                        v-bind:postMedia="postMedia"
                                        v-bind:sponsoredFeed="Boolean(sponsoredAdData)"
                                        v-bind:isPriority="position === 1"
                                    v-bind:openReelsOnTap="true"
                                        v-on:playback-visible="prepareReelsEntry"
                                    v-on:open-reels="openReelsViewer"
                                    v-bind:key="postData.id"></PublicationVideo>
                                </template>
                                <template v-else-if="PostTypeUtils.isDocument(postData.type)">
                                    <PublicationDocument v-bind:postMedia="postMedia"></PublicationDocument>
                                </template>
                                <template v-else-if="PostTypeUtils.isAudio(postData.type)">
                                    <PublicationAudio v-bind:postMedia="postMedia" v-bind:label="postData.relations.user.name" v-bind:key="postData.id"></PublicationAudio>
                                </template>
                            </div>
                            <div class="overflow-hidden mb-4" v-else-if="postHasPoll">
                                <PublicationPoll v-bind:postPoll="postPoll"></PublicationPoll>
                            </div>
                            <div v-else-if="postData.meta.is_quoting" class="overflow-hidden mb-2">
                                <PublicationQuote v-if="quotedPost" v-bind:quotedPost="quotedPost" v-bind:key="postData.id"></PublicationQuote>
                                <PublicationQuotePlaceholder v-else></PublicationQuotePlaceholder>
                            </div>
                            <div v-else-if="postLinkSnapshot" class="overflow-hidden mb-2">
                                <a v-bind:href="postLinkSnapshot.url" target="_blank">
                                    <LinkSnapshot v-bind:linkSnapshot="postLinkSnapshot"></LinkSnapshot>
                                </a>
                            </div>
                        </slot>
                    </template>
                    <slot name="sponsored-cta"></slot>
                    <div class="block" v-if="postReactions.length">
                        <ReactionsViewer v-bind:postHash="postData.hash_id" v-on:add="addReaction" v-on:more="openReactionsPicker" v-bind:reactions="postReactions"></ReactionsViewer>
                    </div>
                    <div class="block mb-3 -ml-1">
                        <div class="flex items-center">
                            <div class="shrink-0 relative leading-zero">
                                <PrimaryIconButton iconSize="icon-normal" v-on:click.stop="openReactionsPicker" v-longpress:350="openReactionsPicker" iconName="heart-rounded" :aria-label="$t('dd.add_reaction')" iconType="line"></PrimaryIconButton>
                                <PrimaryTransition v-if="state.isReactionPickerOpen">
                                    <div class="absolute left-0 bottom-8 origin-top-left z-20">
                                        <ReactionsPicker
                                            v-on:add="addReaction"
                                        v-outside-click="closeReactionsPicker"></ReactionsPicker>
                                    </div>
                                </PrimaryTransition>
                            </div>

                            <div class="shrink-0 leading-zero relative">
                                <PrimaryIconButton v-on:click.stop="sharePost" iconSize="icon-normal" iconName="share-06" :aria-label="$t('labels.share_post')" iconType="line"></PrimaryIconButton>
                            <span v-if="postData.shares_count.raw" class="text-par-s text-lab-sc">{{ postData.shares_count.formatted }}</span>
								<PrimaryTransition v-if="state.isSharePostOpen">
									<div class="absolute left-0 bottom-8 origin-top-left z-20">
										<PublicationShare v-outside-click="cancelSharePost" v-on:click.stop="cancelSharePost" v-bind:postLink="postLink"></PublicationShare>
									</div>
								</PrimaryTransition>
							</div>
                            <div v-if="(actionsOnly || !postData.relations.comments.length) && !isOnPostPage" class="shrink-0">
                                <RouterLink v-bind:to="{ name: 'publication_index', params: { hash_id: postData.hash_id }, query: postCommentQuery }">
                                    <PrimaryIconButton iconSize="icon-normal" iconName="message-circle-02" :aria-label="$t('labels.comments')" iconType="line"></PrimaryIconButton>
                                    <span v-if="actionsOnly && postData.comments_count.raw" class="text-par-s">{{ postData.comments_count.formatted }}</span>
                                </RouterLink>
                            </div>

                            <template v-if="isOnPostPage">
                                <PrimaryIconButton v-bind:disabled="true" iconSize="icon-normal" iconName="message-circle-02" :aria-label="$t('labels.comments')" iconType="line"></PrimaryIconButton>
                            </template>

                            <div class="flex-1 overflow-hidden">
                                <div v-if="!actionsOnly && !isOnPostPage" class="flex items-center h-x-small-avatar">
                                    <div v-if="postData.relations.comments.length" class="flex ml-1">
                                        <div v-for="comment in postData.relations.comments" v-bind:key="comment.id" class="-ml-2 first:ml-0 border rounded-full border-fill-pr">
                                            <AvatarExtraSmall v-bind:avatarSrc="comment.user.avatar_url"></AvatarExtraSmall>
                                        </div>
                                    </div>

                                    <div class="flex-1 overflow-hidden ml-2">
                                        <RouterLink v-bind:to="{ name: 'publication_index', params: { hash_id: postData.hash_id }, query: postCommentQuery }" class="text-par-s text-lab-sc truncate block hover:text-brand-900">
                                            <template v-if="postData.relations.comments.length">
                                                {{ $t('labels.show_all_comments') }} ({{ postData.comments_count.formatted }})
                                            </template>
                                            <template v-else>
                                                {{ $t('labels.leave_comment') }}
                                            </template>
                                        </RouterLink>
                                    </div>
                                </div>
                            </div>
                            <div class="shrink-0 self-end">
                                <ViewsCounter :enabled="postData.meta.post_engagement?.insights" :post-hash="postData.hash_id" v-bind:counterValue="postData.views_count.formatted"></ViewsCounter>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

    </div>
</template>

<script>
    import { defineComponent, defineAsyncComponent, reactive, computed, ref } from 'vue';
    import { useRoute, useRouter } from 'vue-router';
    import { PostTypeUtils } from '@/kernel/enums/post/post.type.js';
    import { colibriEventBus } from '@/kernel/events/bus/index.js';
    import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
    import { recordSponsoredSocialEvent } from '@/kernel/services/ads/sponsored-social.js';
    import { useLightboxStore } from '@D/store/lightbox/lightbox.store.js';
    import { colibriTranslator } from '@/kernel/services/translator/index.js';
    import { acceptPostMutationResponse, publishPostEngagement, usePostEngagementSync } from '@/kernel/vue/composables/post-engagement/index.js';
    import { applyOptimisticReaction } from '@/kernel/services/reactions/optimistic.js';
    import { useFeedPostTelemetry } from '@/kernel/vue/composables/feed-telemetry/index.js';

    import AvatarSmall from '@D/components/general/avatars/AvatarSmall.vue';
    import FollowPillButton from '@D/components/inter-ui/buttons/follows/FollowPillButton.vue';
    import DropdownButton from '@D/components/general/dropdowns/parts/DropdownButton.vue';
    import AdDisclosureMenu from '@/kernel/vue/components/ads/AdDisclosureMenu.vue';
    import DropdownMenu from '@D/components/general/dropdowns/parts/DropdownMenu.vue';
    import DropdownMenuItem from '@D/components/general/dropdowns/parts/DropdownMenuItem.vue';
    import DropdownReactions from '@D/components/general/dropdowns/parts/DropdownReactions.vue';
    import ViewsCounter from '@/kernel/vue/components/general/counters/ViewsCounter.vue';
    import PrimaryIconButton from '@D/components/inter-ui/buttons/PrimaryIconButton.vue';
    import TextTranslateButton from '@D/components/inter-ui/buttons/TextTranslateButton.vue';
    import TranslationService from '@D/components/general/TranslationService.vue';
    import PublicationQuote from '@D/components/timeline/feed/parts/quote/PublicationQuote.vue';
    import { useExploreReelsStore } from '@D/store/explore/reels.store.js';

    // This component is used to display a publication in the timeline feed.
    // It is used in the BookmarksPostsPage component.
    // Changes to this component will affect the timeline feed and the bookmarks page.

    export default defineComponent({
        emits: ['hide-ad'],
        props: {
            isPinned: {
                type: Boolean,
                default: false
            },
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
        setup: function(props) {
            const route = useRoute();
            const router = useRouter();
            const state = reactive({
                isMenuOpen: false,
                isReactionPickerOpen: false,
                isTranslating: false,
                isTranslated: false,
                isSharePostOpen: false
            });

            const postTranslatedContent = ref('');
            const postData = computed(() => {
                return props.postData;
            });
            usePostEngagementSync(postData);
            const publicationRootRef = ref(null);

            const lightboxStore = useLightboxStore();
            const reelsStore = useExploreReelsStore();

            useFeedPostTelemetry({
                targetRef: publicationRootRef,
                postData: postData,
                feedSessionId: computed(() => props.feedSessionId),
                feedType: computed(() => props.feedType),
                position: computed(() => props.position),
                source: computed(() => props.source),
                refreshReason: computed(() => props.refreshReason)
            });

            const openReactionsPicker = function() {
                state.isMenuOpen = false;
                debounce(() => {
                    state.isReactionPickerOpen = true;
                }, 50);
            }

            const closeReactionsPicker = function() {
                state.isReactionPickerOpen = false;
            }

            const postContent = computed(() => {
                return state.isTranslated ? postTranslatedContent.value : postData.value.content;
            });

            const postLink = computed(() => {
                return base_url(`publication/${postData.value.hash_id}`);
            });

            return {
                toggleMenu: () => {
                    state.isMenuOpen = !state.isMenuOpen;
                },
                postContent: postContent,
                openReactionsPicker: openReactionsPicker,
                PostTypeUtils: PostTypeUtils,
                closeReactionsPicker: closeReactionsPicker,
                postData: postData,
                publicationRootRef: publicationRootRef,
                state: state,
				prepareReelsEntry: () => {
                    if(props.source === 'home' && !props.sponsoredAdId && !props.sponsoredAdData && postData.value?.hash_id) {
                        reelsStore.prepareHomeEntry(postData.value.hash_id);
                    }
                },
                openReelsViewer: (playbackState = {}) => {
                    if(! postData.value?.hash_id) {
                        return;
                    }

                    if(! props.sponsoredAdId) {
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
                isSensitive: computed(() => {
                    return postData.value.meta.is_sensitive;
                }),
                userLocaleName: embedder('locale_name'),
                addReaction: (reactionId) => {
                    closeReactionsPicker();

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
                postHasMedia: computed(() => {
                    return postData.value.relations.media?.length;
                }),
                postHasPoll: computed(() => {
                    return postData.value.relations.poll;
                }),
                postHasContent: computed(() => {
                    return postData.value.content.length;
                }),
                postLinkSnapshot: computed(() => {
                    return postData.value.relations.link_snapshot;
                }),
                quotedPost: computed(() => {
                    return postData.value.relations.quoted_post;
                }),
                isTranslatable: computed(() => {
                    return postData.value.meta.is_translatable;
                }),
                postMedia: computed(() => {
                    return postData.value.relations.media;
                }),
                postPoll: computed(() => {
                    return postData.value.relations.poll;
                }),
				postLink: postLink,
                postReactions: computed(() => {
                    return postData.value.relations.reactions;
                }),
                lightboxImages: () => {
                    lightboxStore.add({
                        albumName: `${postData.value.relations.user.name} ${postData.value.relations.user.caption}`,
                        date: postData.value.date.iso,
                        images: postData.value.relations.media.map((item) => {
                            return item.source_url;
                        })
                    });
                },
                postUserCaption: computed(() => {
                    return postData.value.relations.user.caption;
                }),
                canDeletePost: computed(() => {
                    return postData.value.meta.permissions.can_delete;
                }),
                canEditPost: computed(() => {
                    return postData.value.meta.permissions.can_edit;
                }),
                canReportPost: computed(() => {
                    return postData.value.meta.permissions.can_report;
                }),
                editPost: () => {
                    colibriEventBus.emit('post-editor:open', {
                        editPost: postData.value
                    });
                },
                mentionAuthor: () => {
                    colibriEventBus.emit('post-editor:open', {
                        mentionName: postData.value.relations.user.username
                    });
                },
                bookmarkPost: () => {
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
                            toastSuccess(__t('toast.post.unbookmarked'));
                        }
                    }).catch((error) => {
                        if (error.response) {
                            toastError(error.response.data.message);
                        }
                    });
                },
                translate: async () => {
                    if (state.isTranslating || state.isTranslated) {
                        return false;
                    }

                    state.isTranslating = true;
                    const translatedText = await colibriTranslator().translate(postContent.value);

                    if (translatedText) {
                        postTranslatedContent.value = translatedText;
                        state.isTranslated = true;
                    }

                    state.isTranslating = false;
                },
                cancelTranslation: () => {
                    state.isTranslated = false;
                    postTranslatedContent.value = '';
                },
                copyContent: () => {
                    navigator.clipboard.writeText(postContent.value).then(() => {
                        toastSuccess(__t('toast.post.content_copied'), 1000);
                    });
                },
                copyLink: () => {
                    navigator.clipboard.writeText(postLink.value).then(() => {
                        toastSuccess(__t('toast.post.link_copied'), 1000);
                    });
                },
                reportPost: () => {
                    colibriEventBus.emit('report:open', {
                        type: 'post',
                        reportableId: postData.value.id
                    });
                },
				quotePost: () => {
					colibriEventBus.emit('post-editor:open', {
						quotePostId: postData.value.id
					});
				},
                sharePost: () => {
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

					debounce(() => {
						state.isSharePostOpen = true;
					}, 50);
                },
				cancelSharePost: () => {
					state.isSharePostOpen = false;
				},
                postCommentQuery: computed(() => {
                    const campaign = props.campaignTracking || props.sponsoredAdData;
                    return campaign ? { ad_id: campaign.id, delivery_id: campaign.delivery_id, ad_placement: campaign.placement || 'feed' } : {};
                }),
                isOnPostPage: computed(() => {
                    return !props.actionsOnly && route.name === 'publication_index';
                })
            }
        },
        components: {
            AvatarSmall: AvatarSmall,
            FollowPillButton: FollowPillButton,
            DropdownButton: DropdownButton,
            AdDisclosureMenu: AdDisclosureMenu,
            DropdownMenu: DropdownMenu,
            DropdownMenuItem: DropdownMenuItem,
            DropdownReactions: DropdownReactions,
            PrimaryIconButton: PrimaryIconButton,
            TextTranslateButton: TextTranslateButton,
            PublicationQuote: PublicationQuote,
            ReactionsViewer: defineAsyncComponent(() => {
                return import('@/kernel/vue/components/reactions/ReactionsViewer.vue');
            }),
            ViewsCounter: ViewsCounter,
            TranslationService: TranslationService,
            ReactionsPicker: defineAsyncComponent(() => {
                return import('@D/components/reactions/ReactionsPicker.vue');
            }),
            PublicationImage: defineAsyncComponent(() => {
                return import('@D/components/timeline/feed/parts/media/PublicationImage.vue');
            }),
            PublicationGif: defineAsyncComponent(() => {
                return import('@D/components/timeline/feed/parts/media/PublicationGif.vue');
            }),
            PublicationVideo: defineAsyncComponent(() => {
                return import('@D/components/timeline/feed/parts/media/PublicationVideo.vue');
            }),
            PublicationDocument: defineAsyncComponent(() => {
                return import('@D/components/timeline/feed/parts/media/PublicationDocument.vue');
            }),
            PublicationAudio: defineAsyncComponent(() => {
                return import('@D/components/timeline/feed/parts/media/PublicationAudio.vue');
            }),
            PublicationPoll: defineAsyncComponent(() => {
                return import('@D/components/timeline/feed/parts/poll/PublicationPoll.vue');
            }),
            PublicationText: defineAsyncComponent(() => {
                return import('@D/components/timeline/feed/parts/text/PublicationText.vue');
            }),
            AvatarExtraSmall: defineAsyncComponent(() => {
                return import('@D/components/general/avatars/AvatarExtraSmall.vue');
            }),
			PublicationShare: defineAsyncComponent(() => {
				return import('@D/components/timeline/feed/parts/share/PublicationShare.vue');
			}),
            PublicationQuotePlaceholder: defineAsyncComponent(() => {
                return import('@D/components/timeline/feed/parts/quote/PublicationQuotePlaceholder.vue');
            }),
            LinkSnapshot: defineAsyncComponent(() => {
                return import('@D/components/media/links/LinkSnapshot.vue');
            })
        }
    });
</script>
