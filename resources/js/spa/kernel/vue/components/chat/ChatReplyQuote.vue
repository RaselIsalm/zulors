<template>
    <span class="flex max-w-full min-w-0 items-center gap-2 rounded-lg border-s-2 bg-black/5 px-2 py-1.5 dark:bg-white/10" :style="{ borderInlineStartColor: replyData.participant?.color }">
        <span class="min-w-0 flex-1">
            <span class="block truncate text-xs font-semibold">{{ replyData.user?.name || replyData.user?.username }}</span>
            <span class="line-clamp-2 break-words text-xs leading-snug [overflow-wrap:anywhere]">{{ quote }}</span>
        </span>
        <img v-if="thumbnail" class="size-8 shrink-0 rounded object-cover" :src="thumbnail" alt="" loading="lazy" />
    </span>
</template>

<script setup>
import { computed } from 'vue';

const props = defineProps({ replyData: { type: Object, required: true } });
const media = computed(() => props.replyData.relations?.media);
const snapshot = computed(() => props.replyData.link_snapshot || props.replyData.relations?.link_snapshot);
const thumbnail = computed(() => {
    if (['video', 'video_circle'].includes(props.replyData.type)) return media.value?.thumbnail_url;
    if (props.replyData.type === 'image') return media.value?.thumbnail_url || media.value?.source_url;
    return null;
});
const typeLabels = { image: 'image_message', video: 'video_message', video_circle: 'video_message',
    audio: 'audio_message', document: 'document', location: 'location' };
const quote = computed(() => snapshot.value?.title || snapshot.value?.url
    || (typeLabels[props.replyData.type] ? __t('labels.' + typeLabels[props.replyData.type]) : props.replyData.content));
</script>
