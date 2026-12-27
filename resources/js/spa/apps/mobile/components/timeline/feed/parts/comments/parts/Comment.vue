<template>
    <div ref="commentRoot" class="flex px-4 py-2 select-none [-webkit-user-select:none] [-webkit-touch-callout:none] active:bg-fill-qt relative" v-longpress="openContextMenu">
        <div class="w-avatar-small shrink-0">
            <AvatarExtraSmall v-bind:avatarSrc="commentData.relations.user.avatar_url"></AvatarExtraSmall>
        </div>
        <div class="flex-1 overflow-hidden pl-2">
            <div class="block leading-none mb-1">
                <div class="inline-flex items-center gap-1">
                    <h3 class="text-par-n font-semibold text-lab-pr2">
                        {{ commentData.relations.user.name }}
                    </h3>
                    <span class="text-par-s text-lab-sc">
                        {{ commentData.date.time_ago }}
                    </span>
                    <span v-if="commentData.is_edited" class="text-par-s text-lab-sc">· Edited</span>
                </div>
            </div>
            <div v-if="commentData.has_parent" class="overflow-hidden mb-1">
                <div class="cursor-pointer">
                    <!-- TODO: Show parent comment in popup element if clicked -->
                    <template v-if="commentData.deleted">
                        <p class="text-cap-l text-lab-sc break-words italic">
                            {{ $t('labels.comment_was_deleted') }}
                        </p>
                    </template>
                    <template v-else>
                        <h3 class="inline-flex items-center gap-1 text-par-s font-semibold text-brand-900 leading-none">
                            <SvgIcon name="share-06" type="line" classes="size-icon-x-small transform -scale-x-100"></SvgIcon> {{ commentData.relations.parent.user.name }}
                        </h3>
                        <p class="text-par-n text-lab-pr3 break-words line-clamp-1">
                            {{ commentData.relations.parent.content }}
                        </p>
                    </template>
                </div>
            </div>
            <CommentText v-bind:commentContent="commentData.content"></CommentText>
            <button v-if="commentData.media?.length" class="mt-2 block max-w-full" v-on:click="state.previewOpen = true">
                <img v-bind:src="commentData.media[0].source_url" v-bind:alt="'Photo by ' + commentData.relations.user.name" class="max-w-full rounded-xl object-contain" style="max-height:70vh" loading="lazy">
            </button>
            <div v-if="! commentData.deleted">
                <div class="mt-2" v-if="hasReactions">
                    <ReactionsViewer v-on:add="addReaction" v-on:more="openReactionsPicker" v-bind:reactions="commentData.relations.reactions"></ReactionsViewer>
                </div>
            </div>
            <div v-if="! commentData.deleted">
                <div class="flex items-center gap-4">
                <MarginalTextButton buttonColor="text-lab-sc/70" v-on:click="openReactionsPicker" v-longpress:500="openReactionsPicker" v-bind:buttonText="$t('labels.like')"></MarginalTextButton>
                <MarginalTextButton
                    buttonColor="text-lab-sc/70"
                    v-on:click="reply"
                v-bind:buttonText="$t('labels.reply')"></MarginalTextButton>
                </div>
            </div>
        </div>

    </div>

    <LongPressContextMenu
        v-bind:open="state.isMenuOpen"
        v-bind:anchor="state.menuAnchor"
        v-bind:actions="contextActions"
        v-on:close="closeContextMenu"
        v-on:action="handleContextAction"
        v-on:reaction="addReaction"
        v-on:more="openReactionsPicker"
    ></LongPressContextMenu>

    <ActionSheet v-if="state.isReactionPickerOpen" v-on:close="closeReactionsPicker">
        <ReactionsPicker v-on:add="addReaction"></ReactionsPicker>
    </ActionSheet>

    <div v-if="state.previewOpen" class="fixed inset-0 z-[100] bg-black/95 flex items-center justify-center p-3" v-on:click="state.previewOpen = false">
        <button class="absolute top-5 right-5 text-white text-3xl" aria-label="Close photo preview">×</button>
        <img v-bind:src="commentData.media?.[0]?.source_url" class="max-w-full object-contain" style="max-height:94vh" v-on:click.stop>
    </div>
</template>

<script>
    import { defineComponent, defineAsyncComponent, ref, reactive, computed, toRef } from 'vue';
    import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
    import { colibriEventBus } from '@/kernel/events/bus/index.js';
    
    import AvatarExtraSmall from '@M/components/general/avatars/AvatarExtraSmall.vue';
    import PrimaryIconButton from '@M/components/inter-ui/buttons/PrimaryIconButton.vue';
    import ActionSheet from '@M/components/general/sheets/ActionSheet.vue';
    import MarginalTextButton from '@M/components/inter-ui/buttons/MarginalTextButton.vue';
    import CommentText from '@M/components/timeline/feed/parts/comments/parts/CommentText.vue';
    import LongPressContextMenu from '@M/components/general/sheets/LongPressContextMenu.vue';

    export default defineComponent({
        props: {
            commentData: {
                type: Object,
                default: {}
            }
        },
        emits: ['reply', 'delete'],
        setup: function(props, context) {
            const commentData = toRef(props, 'commentData');
            const commentRoot = ref(null);
            const state = reactive({
                isMenuOpen: false,
                isReactionPickerOpen: false,
                previewOpen: false,
                menuAnchor: null
            });

            const openReactionsPicker = function() {
                state.isReactionPickerOpen = true;
                state.isMenuOpen = false;
            }

            const closeReactionsPicker = function() {
                state.isReactionPickerOpen = false;
            }

            const closeContextMenu = function() {
                state.isMenuOpen = false;
            }

            const openContextMenu = function() {
                if (! commentData.value.deleted) {
                    state.menuAnchor = commentRoot.value?.getBoundingClientRect?.() || null;
                    state.isMenuOpen = true;
                }
            }

            const canDeleteComment = computed(() => commentData.value.meta?.permissions?.can_delete === true);
            const canEditComment = computed(() => commentData.value.meta?.permissions?.can_edit === true);

            const reply = function() {
                colibriEventBus.emit('publication-comment:reply', {
                    commentData: commentData.value
                });
            }

            const copyCommentText = function() {
                if (! navigator.clipboard?.writeText) return;

                navigator.clipboard.writeText(commentData.value.content).then(() => {
                    toastSuccess(__t('toast.comment.comment_text_copied'), 1000);
                }).catch((error) => toastError(error));
            }

            const editComment = function() {
                colibriEventBus.emit('publication-comment:edit', { commentData: commentData.value });
            }

            const reportComment = function() {
                colibriEventBus.emit('report:open', { type: 'comment', reportableId: commentData.value.id });
            }

            const deleteComment = function() {
                context.emit('delete', commentData.value.id);
            }

            const contextActions = computed(() => {
                const actions = [
                    { key: 'more-reactions', iconName: 'heart-rounded', textLabel: __t('dd.add_reaction') },
                    { key: 'reply', iconName: 'pencil-line', textLabel: __t('dd.comment.reply_to_comment', { name: commentData.value.relations.user.name }) },
                    { key: 'copy', iconName: 'copy-06', textLabel: __t('dd.copy_text') }
                ];

                if (canEditComment.value) {
                    actions.push({ key: 'edit', iconName: 'pencil-line', textLabel: 'Edit comment' });
                }

                if (commentData.value.meta?.permissions?.can_report) {
                    actions.push({ key: 'report', iconName: 'annotation-alert', textLabel: 'Report comment' });
                }

                if (canDeleteComment.value) {
                    actions.push({ key: 'delete', iconName: 'trash-04', itemColor: 'text-red-900', textLabel: __t('dd.comment.delete_comment'), destructive: true });
                }

                return actions;
            });

            const handleContextAction = function(actionKey) {
                closeContextMenu();

                switch (actionKey) {
                    case 'more-reactions': return openReactionsPicker();
                    case 'reply': return reply();
                    case 'copy': return copyCommentText();
                    case 'edit': return editComment();
                    case 'report': return reportComment();
                    case 'delete': return deleteComment();
                }
            }

            return {
                state: state,
                commentRoot: commentRoot,
                commentData: commentData,
                closeReactionsPicker: closeReactionsPicker,
                openReactionsPicker: openReactionsPicker,
                closeContextMenu: closeContextMenu,
                openContextMenu: openContextMenu,
                contextActions: contextActions,
                handleContextAction: handleContextAction,
                hasReactions: computed(() => {
                    return commentData.value.relations.reactions.length;
                }),
                reply: reply,
                copyCommentText: copyCommentText,
                canDeleteComment: canDeleteComment,
                canEditComment: canEditComment,
                editComment: editComment,
                reportComment: reportComment,
                deleteComment: deleteComment,
                addReaction: (reactionId) => {
                    closeContextMenu();
                    closeReactionsPicker();

                    colibriAPI().userTimeline().with({
                        unified_id: reactionId,
                        comment_id: commentData.value.id
                    }).sendTo('comment/reaction/add').then((response) => {
                        commentData.value.relations.reactions = response.data.data;
                    }).catch((error) => {
                        if (error.response) {
                            toastError(error.response.data.message);
                        }
                    });
                }
            }
        },
        components: {
            ReactionsViewer: defineAsyncComponent(() => {
                return import('@/kernel/vue/components/reactions/ReactionsViewer.vue');
            }),
            ReactionsPicker: defineAsyncComponent(() => {
                return import('@M/components/reactions/ReactionsPicker.vue');
            }),
            AvatarExtraSmall: AvatarExtraSmall,
            PrimaryIconButton: PrimaryIconButton,
            ActionSheet: ActionSheet,
            MarginalTextButton: MarginalTextButton,
            CommentText: CommentText,
            LongPressContextMenu: LongPressContextMenu
        }
    });
</script>
