<template>
    <button v-if="enabled" type="button" class="reaction-people-trigger min-h-11 min-w-11 rounded-full px-1.5 py-2 text-inherit focus-visible:outline focus-visible:outline-2 focus-visible:outline-brand-900" :aria-label="$t('labels.reaction_people.open')" aria-haspopup="dialog" @click.stop="open = true" @pointerdown.stop @touchstart.stop>
        <slot />
    </button>
    <span v-else><slot /></span>
    <ReactionPeopleList v-if="open" :post-hash="postHash" :initial-reaction="reaction" @close="open = false" />
</template>

<script setup>
import { defineAsyncComponent, ref } from 'vue';
defineProps({ postHash: { type: String, required: true }, reaction: { type: String, default: '' } });
const open = ref(false);
const enabled = embedder('config.reaction_people_enabled') !== false;
const ReactionPeopleList = defineAsyncComponent(() => import('./ReactionPeopleList.vue'));
</script>
