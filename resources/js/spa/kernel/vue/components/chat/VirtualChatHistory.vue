<template>
    <div ref="root" style="overflow-anchor: none" data-testid="virtual-chat-history">
        <div aria-hidden="true" :style="{ height: offsets[Math.min(start, messages.length)] + 'px' }"></div>
        <div v-for="(message, offset) in visible" :key="message.id" :data-chat-message-id="message.id" :data-virtual-index="start + offset">
            <slot :message="message" :index="start + offset"></slot>
        </div>
        <div aria-hidden="true" :style="{ height: Math.max(0, offsets[messages.length] - offsets[Math.min(end, messages.length)]) + 'px' }"></div>
    </div>
</template>
<script setup>
import { computed, ref, watch, onMounted, onBeforeUnmount, nextTick } from 'vue';

const props = defineProps({ messages: { type: Array, required: true }, scrollContainer: Object });
const root = ref(null);
const start = ref(0);
const end = ref(50);
const version = ref(0);
const heights = new Map();
let observer;
let container;
let frame;
const offsets = computed(() => {
    version.value;
    const values = [0];
    for (const message of props.messages) values.push(values.at(-1) + (heights.get(String(message.id)) || 88));
    return values;
});
const visible = computed(() => props.messages.slice(start.value, end.value));
function locate(position) {
    let low = 0, high = props.messages.length;
    while (low < high) {
        const middle = (low + high) >>> 1;
        if (offsets.value[middle] < position) low = middle + 1;
        else high = middle;
    }
    return Math.max(0, low - 1);
}
function refresh() {
    if (!container || !root.value) return;
    const y = Math.max(0, container.getBoundingClientRect().top - root.value.getBoundingClientRect().top);
    start.value = Math.max(0, locate(y) - 10);
    end.value = Math.min(props.messages.length, Math.max(start.value + 30, Math.min(start.value + 120, locate(y + container.clientHeight) + 12)));
}
function schedule() {
    cancelAnimationFrame(frame);
    frame = requestAnimationFrame(refresh);
}
async function observe() {
    await nextTick();
    observer?.disconnect();
    for (const node of root.value?.querySelectorAll('[data-virtual-index]') || []) observer?.observe(node);
}
watch(() => props.scrollContainer, value => {
    container?.removeEventListener('scroll', schedule);
    container = value;
    container?.addEventListener('scroll', schedule, { passive: true });
    schedule();
}, { immediate: true });
watch([start, end, () => props.messages, () => props.messages.length], () => { observe(); schedule(); }, { flush: 'post' });
onMounted(() => {
    observer = new ResizeObserver(entries => {
        let changed = false;
        let adjustment = 0;
        const viewportTop = container?.getBoundingClientRect().top || 0;
        for (const entry of entries) {
            const key = entry.target.dataset.chatMessageId;
            const next = entry.borderBoxSize?.[0]?.blockSize || entry.target.getBoundingClientRect().height;
            const previous = heights.get(key) || 88;
            if (Math.abs(next - previous) < 0.5) continue;
            heights.set(key, next); changed = true;
            if (entry.target.getBoundingClientRect().bottom < viewportTop) adjustment += next - previous;
        }
        if (changed) { version.value++; if (container && adjustment) container.scrollTop += adjustment; schedule(); }
    });
    observe(); schedule();
});
onBeforeUnmount(() => { observer?.disconnect(); container?.removeEventListener('scroll', schedule); cancelAnimationFrame(frame); });
async function scrollToMessage(id) {
    const index = props.messages.findIndex(message => String(message.id) === String(id));
    if (index < 0 || !container || !root.value) return false;
    const origin = root.value.getBoundingClientRect().top - container.getBoundingClientRect().top + container.scrollTop;
    container.scrollTop = origin + offsets.value[index] - container.clientHeight / 2;
    start.value = Math.max(0, index - 10);
    end.value = Math.min(props.messages.length, index + 20);
    await nextTick();
    await observe();
    return true;
}
defineExpose({ scrollToMessage, refresh });
</script>
