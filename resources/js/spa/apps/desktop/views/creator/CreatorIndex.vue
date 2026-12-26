<template>
    <div class="my-top-offset mx-auto max-w-5xl px-4 pb-10">
        <div class="mb-5"><PageTitle :has-back="true" icon-type="line" :title-text="$t('creator.dashboard_title')" /></div>
        <CreatorOverview @create-post="createPost" @create-story="createStory" />
    </div>
</template>

<script setup>
import PageTitle from '@D/components/layout/PageTitle.vue';
import CreatorOverview from '@/kernel/vue/components/creator/CreatorOverview.vue';
import { colibriEventBus } from '@/kernel/events/bus/index.js';
import { useStoriesEditorStore } from '@D/store/stories/editor.store.js';

const storyEditor = useStoriesEditorStore();
const createPost = () => colibriEventBus.emit('post-editor:open');
const createStory = () => storyEditor.openEditor();
</script>
