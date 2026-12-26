<template>
    <div class="pb-24">
        <Toolbar :title="$t('creator.dashboard_title')" icon-type="line" @close="$router.back()" />
        <div class="mx-auto max-w-5xl px-4 pb-5 pt-3">
            <CreatorOverview @create-post="createPost" @create-story="createStory" />
        </div>
    </div>
</template>

<script setup>
import { useRouter } from 'vue-router';
import Toolbar from '@M/components/layout/Toolbar.vue';
import CreatorOverview from '@/kernel/vue/components/creator/CreatorOverview.vue';

const router = useRouter();
const createPost = () => router.push({ name: 'post_editor' });
const createStory = () => router.push({ name: 'story_editor' });
</script>
