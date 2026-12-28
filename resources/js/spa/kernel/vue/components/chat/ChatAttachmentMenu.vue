<template>
    <div ref="panel" class="absolute right-0 bottom-full z-[70] mb-2 w-56 max-w-[calc(100vw-2rem)] overflow-y-auto overscroll-contain rounded-2xl border border-bord-pr bg-bg-pr py-1 shadow-xl" :style="{ maxHeight: menuHeight + 'px' }"
        role="group" :aria-label="$t('chat.attachment_actions')" v-outside-click="closeOutside" @keydown.esc.stop.prevent="$emit('close', true)">
        <button v-for="option in options" :key="option.action" type="button"
            class="flex min-h-11 w-full items-center gap-3 px-4 py-2 text-left text-par-s font-normal text-lab-pr hover:bg-fill-qt focus-visible:bg-fill-qt focus-visible:outline-offset-[-2px]"
            @click="$emit('select', option.action)">
            <span aria-hidden="true" class="size-5 shrink-0"><SvgIcon type="line" :name="option.icon" classes="size-full" /></span>
            <span>{{ $t(option.label) }}</span>
        </button>
    </div>
</template>

<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';

const emit = defineEmits(['close', 'select']);
const options = [
    { action: 'camera', label: 'chat.open_camera', icon: 'camera-01' },
    { action: 'image', label: 'chat.choose_image', icon: 'image-01' },
    { action: 'audio', label: 'chat.choose_audio', icon: 'music-note-01' },
    { action: 'video', label: 'chat.attachment_video', icon: 'video-recorder' },
    { action: 'document', label: 'chat.attachment_file', icon: 'file-attachment-01' },
    { action: 'location', label: 'chat.attachment_location', icon: 'marker-pin-01' },
];
const panel = ref(null);
const menuHeight = ref(280);

function updateHeight() {
    const anchor = panel.value?.parentElement?.getBoundingClientRect();
    if (anchor) menuHeight.value = Math.min(300, Math.max(44, anchor.top - (window.visualViewport?.offsetTop || 0) - 16));
}

function closeOutside(event) {
    if (!panel.value?.parentElement?.contains(event?.target)) emit('close', false);
}

onMounted(() => {
    updateHeight();
    window.addEventListener('resize', updateHeight);
    window.visualViewport?.addEventListener('resize', updateHeight);
    window.visualViewport?.addEventListener('scroll', updateHeight);
    panel.value?.querySelector('button')?.focus({ preventScroll: true });
});

onBeforeUnmount(() => {
    window.removeEventListener('resize', updateHeight);
    window.visualViewport?.removeEventListener('resize', updateHeight);
    window.visualViewport?.removeEventListener('scroll', updateHeight);
});
</script>
