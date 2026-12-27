<template>
    <div class="flex items-center gap-2 px-4">
        <div
            v-on:click="replyToStory"
            class="smoothing border border-white px-4 h-10 flex items-center overflow-hidden rounded-full flex-1"
            v-bind:class="[state.sendingMessage ? 'opacity-40 cursor-not-allowed' : 'opacity-80 cursor-pointer active:opacity-100']"
        >
            <span class="text-par-s text-white leading-none block truncate">
                {{ state.sendingMessage ? $t('story.reply_story_author_sending') : $t('story.reply_story_author', { name: playerState.storyAuthor.name }) }}
            </span>
        </div>
        <div class="shrink-0">
            <ReactionActionButton
                ref="reactionButtonRef"
                v-bind:active="hasLiked"
                v-bind:selectedImageUrl="selectedReactionImageUrl"
                v-bind:buttonClass="'outline-hidden cursor-pointer inline-flex min-h-11 min-w-11 touch-manipulation select-none items-center justify-center rounded-full leading-zero transition-transform duration-150 active:scale-90'"
                v-on:toggle="toggleLike"
                v-on:longpress="pauseForPicker"
                v-on:close="closePicker"
            >
                <template #picker>
                    <div class="absolute bottom-full right-[-1rem] z-40 mb-2 w-[min(340px,calc(100vw-24px))]" v-on:click.stop>
                        <FeedReactionPopover
                            v-bind:inline="true"
                            v-on:add="reactToStory"
                            v-on:close="closePicker"
                        ></FeedReactionPopover>
                    </div>
                </template>
            </ReactionActionButton>
        </div>
    </div>
</template>

<script>
    import { computed, defineComponent, inject, reactive, ref } from 'vue';
    import { useRouter } from 'vue-router';
    import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
    import { colibriEventBus } from '@/kernel/events/bus/index.js';
    import { applyOptimisticStoryReaction, reactionImageUrl } from '@/kernel/services/reactions/story-optimistic.js';
    import { useStoriesStore } from '@M/store/stories/stories.store.js';

    import ReactionActionButton from '@/kernel/vue/components/reactions/ReactionActionButton.vue';
    import FeedReactionPopover from '@M/components/timeline/feed/parts/reactions/FeedReactionPopover.vue';

    export default defineComponent({
        setup: function() {
            const playerState = inject('playerState');
            const triggerReactionBurst = inject('triggerReactionBurst', () => {});
            const storiesStore = useStoriesStore();
            const router = useRouter();
            const reactionButtonRef = ref(null);
            const state = reactive({
                sendingMessage: false,
                togglingReaction: false,
                pickerPaused: false
            });

            const haptic = () => {
                if(typeof navigator !== 'undefined' && typeof navigator.vibrate === 'function') {
                    navigator.vibrate(10);
                }
            };

            const closePicker = () => {
                reactionButtonRef.value?.closePicker?.();

                if(state.pickerPaused) {
                    state.pickerPaused = false;
                    colibriEventBus.emit('story:play', 'modal');
                }
            };

            const pauseForPicker = () => {
                state.pickerPaused = true;
                colibriEventBus.emit('story:pause', 'modal');
            };

            const reactToStory = async (reactionId) => {
                if(state.togglingReaction || ! playerState.frameData?.id) {
                    return;
                }

                const frameData = playerState.frameData;
                const currentReactionId = frameData.activity?.reaction_unified_id || null;
                const willReact = currentReactionId !== reactionId;
                const rollback = applyOptimisticStoryReaction(frameData, reactionId);

                if(willReact) {
                    haptic();
                    triggerReactionBurst(reactionId === '2764-fe0f' ? '' : reactionImageUrl(reactionId));
                }

                state.togglingReaction = true;
                closePicker();

                await storiesStore.toggleStoryReaction(frameData.id, reactionId).catch((error) => {
                    rollback();
                    alert(error.message);
                }).finally(() => {
                    state.togglingReaction = false;
                });
            };

            return {
                playerState: playerState,
                state: state,
                reactionButtonRef: reactionButtonRef,
                hasLiked: computed(() => {
                    return !! playerState.frameData?.activity?.has_liked;
                }),
                selectedReactionImageUrl: computed(() => {
                    return playerState.frameData?.activity?.reaction_image_url || null;
                }),
                replyToStory: async () => {
                    if(state.sendingMessage) {
                        return false;
                    }

                    state.sendingMessage = true;

                    await colibriAPI().messenger().with({
                        user_id: playerState.storyAuthor.id
                    }).sendTo('chats/create').then((response) => {
                        const chatData = response.data.data;

                        router.push({
                            name: 'messenger_chat',
                            params: {
                                chat_id: chatData.chat_id
                            }
                        });
                    }).catch((error) => {
                        if(error.response) {
                            alert(error.response.data.message);
                        }
                    }).finally(() => {
                        state.sendingMessage = false;
                    });
                },
                closePicker: closePicker,
                pauseForPicker: pauseForPicker,
                toggleLike: () => reactToStory('2764-fe0f'),
                reactToStory: reactToStory
            }
        },
        components: {
            ReactionActionButton: ReactionActionButton,
            FeedReactionPopover: FeedReactionPopover
        }
    });
</script>
