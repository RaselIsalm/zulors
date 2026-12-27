<template>
    <div class="flex items-center gap-2 px-3">
        <div v-on:click="replyToStory"
            class="smoothing border border-white px-4 h-8 flex items-center overflow-hidden rounded-full flex-1" 
        v-bind:class="[state.sendingMessage ? 'opacity-40 cursor-not-allowed' : 'opacity-70 cursor-pointer hover:opacity-100']">
            <span class="text-cap-l text-white leading-none block truncate">
                {{ state.sendingMessage ? $t('story.reply_story_author_sending') : $t('story.reply_story_author', { name: playerState.storyAuthor.name }) }}
            </span>
        </div>
        <div class="shrink-0">
            <ReactionActionButton
                ref="reactionButtonRef"
                v-bind:active="hasLiked"
                v-bind:selectedImageUrl="selectedReactionImageUrl"
                v-bind:buttonClass="'outline-hidden transition-transform duration-150 inline-flex items-center justify-center rounded-full leading-none size-9 active:scale-90'"
                v-on:toggle="toggleLike"
                v-on:longpress="pauseForPicker"
                v-on:close="closePicker"
            >
                <template #picker>
                    <div class="absolute bottom-full right-0 z-20 mb-2" v-on:click.stop>
                    <ReactionsPicker v-on:add="reactToStory"></ReactionsPicker>
                    </div>
                </template>
            </ReactionActionButton>
        </div>
        <div class="shrink-0">
            <StoryShareButton></StoryShareButton>
        </div>
    </div>
</template>

<script>
    import { computed, defineComponent, inject, reactive, ref } from 'vue';
    import { useRouter } from 'vue-router';
    import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
    import { colibriEventBus } from '@/kernel/events/bus/index.js';
    import { applyOptimisticStoryReaction, reactionImageUrl } from '@/kernel/services/reactions/story-optimistic.js';
    import { useStoriesStore } from '@D/store/stories/stories.store.js';

    import ReactionActionButton from '@/kernel/vue/components/reactions/ReactionActionButton.vue';
    import ReactionsPicker from '@D/components/reactions/ReactionsPicker.vue';
    import StoryShareButton from '@D/views/stories/parts/StoryShareButton.vue';

    export default defineComponent({
        setup: function() {
            // TODO: Implement reply to story.
            // 1. Open a message form.
            // 2. Send a message to the story author.
            // 3. Attach a story snapshot to the message. Use LQIP for the image. Base64 encoded image.
            // 4. Redirect to the chat page.
            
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
                    else {
                        state.sendingMessage = true;

                        await colibriAPI().messenger().with({
                            user_id: playerState.storyAuthor.id
                        }).sendTo('chats/create').then((response) => {
                            let chatData = response.data.data;
    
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
                    }
                },
                closePicker: closePicker,
                pauseForPicker: pauseForPicker,
                toggleLike: () => reactToStory('2764-fe0f'),
                reactToStory: reactToStory
            }
        },
        components: {
            ReactionActionButton: ReactionActionButton,
            ReactionsPicker: ReactionsPicker,
            StoryShareButton: StoryShareButton
        }
    });
</script>
