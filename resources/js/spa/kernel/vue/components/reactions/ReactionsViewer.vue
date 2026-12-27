<template>
    <div>
        <div class="flex flex-wrap">
            <button type="button"
                v-for="reactionItem in reactions" v-bind:key="reactionItem.unified_id"
                v-longpress:500="openPicker"
                v-on:click="$emit('add', reactionItem.unified_id)"
                v-bind:aria-pressed="Boolean(reactionItem.has_reacted)"
                v-bind:class="[reactionItem.has_reacted ? 'bg-fill-pr text-brand-900' : 'bg-fill-sc text-lab-sc']"
                class="rounded-full cursor-pointer last:mr-0 outline-hidden font-medium text-par-m px-1 py-1 mr-1.5 mb-1.5 inline-flex items-center">
                <img class="size-icon-normal md:size-icon-small" v-bind:src="reactionItem.image_url" loading="lazy" alt="Reaction">
                <span class="ml-1 text-par-m md:text-par-n leading-zero mr-1.5 font-mono">{{ getReactionCount(reactionItem) }}</span>
            </button>
        </div>
        <p v-if="testReactionCount" class="mb-1 text-par-s text-lab-sc">
            {{ $t('labels.test_reaction_count', { formatted: testReactionCount.toLocaleString() }, testReactionCount) }}
        </p>
    </div>
</template>

<script>
    import { defineComponent, computed } from 'vue';
    import { getReactionCount, getTestReactionCount } from '@/kernel/services/reactions/counts.js';

    export default defineComponent({
        props: {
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
