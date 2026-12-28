<template>
    <div>
        <div class="flex flex-wrap">
            <div v-for="reactionItem in reactions" :key="reactionItem.unified_id" class="inline-flex items-center mr-1.5 mb-1.5 rounded-full" :class="reactionItem.has_reacted ? 'bg-fill-pr text-brand-900' : 'bg-fill-sc text-lab-sc'">
            <button type="button"
                v-longpress:350="openPicker"
                v-on:click.stop="$emit('add', reactionItem.unified_id)" :aria-label="reactionItem.unified_id"
                v-bind:aria-pressed="Boolean(reactionItem.has_reacted)"
                v-bind:class="[reactionItem.has_reacted ? 'bg-fill-pr text-brand-900' : 'bg-fill-sc text-lab-sc']"
                class="rounded-full cursor-pointer outline-hidden font-medium text-par-m px-1 py-1 inline-flex items-center">
                <img class="size-icon-normal md:size-icon-small" v-bind:src="reactionItem.image_url" loading="lazy" alt="Reaction">
                <span v-if="!postHash" class="ml-1 text-par-m md:text-par-n leading-zero mr-1.5 font-mono">{{ getReactionCount(reactionItem) }}</span>
            </button>
            <ReactionPeopleTrigger v-if="postHash" :post-hash="postHash" :reaction="reactionItem.unified_id"><span class="text-par-m md:text-par-n font-mono">{{ Number(reactionItem.total || 0).toLocaleString() }}</span></ReactionPeopleTrigger>
            </div>
        </div>
        <p v-if="testReactionCount" class="mb-1 text-par-s text-lab-sc">
            {{ $t('labels.test_reaction_count', { formatted: testReactionCount.toLocaleString() }, testReactionCount) }}
        </p>
    </div>
</template>

<script>
    import ReactionPeopleTrigger from './ReactionPeopleTrigger.vue';
    import { defineComponent, computed } from 'vue';
    import { getReactionCount, getTestReactionCount } from '@/kernel/services/reactions/counts.js';

    export default defineComponent({
        components: { ReactionPeopleTrigger },
        props: {
            postHash: { type: String, default: '' },
            isReply: false,
            reactions: {
                type: Array,
                default: () => []
            }
        },
        emits: ['add', 'more'],
        setup(props, context) {
            return {
                getReactionCount,
                testReactionCount: computed(() => getTestReactionCount(props.reactions)),
                openPicker: () => context.emit('more'),
            }
        }
    });
</script>
