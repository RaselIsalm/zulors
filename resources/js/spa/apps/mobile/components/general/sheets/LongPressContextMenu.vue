<template>
    <Teleport to="body">
        <div v-if="open" class="message-context-overlay fixed inset-0 z-[100]" @click.self="close" @keydown.esc.stop.prevent="close" tabindex="-1">
            <div class="absolute inset-0 bg-black/45" @click="close"></div>
            <Transition name="long-context">
                <div v-if="open" ref="panel" role="dialog" aria-label="Message actions" class="message-context-panel fixed z-[101] flex flex-col w-[min(320px,calc(100vw-24px))]" :style="position" @click.stop>
                    <div v-if="showReactions" class="message-context-reactions mb-2 flex shrink-0 items-center justify-between gap-0.5 rounded-full border border-bord-pr bg-bg-pr px-2 py-1.5 shadow-xl">
                        <button v-for="reaction in quickReactions" :key="reaction.id" type="button" v-longpress:500="openMoreReactions" class="flex size-9 shrink-0 items-center justify-center rounded-full text-[23px] hover:bg-fill-qt active:scale-90" :aria-label="reaction.label" @click="selectReaction(reaction.id)">{{ reaction.emoji }}</button>
                        <button type="button" class="flex size-9 shrink-0 items-center justify-center rounded-full text-lab-sc hover:bg-fill-qt" aria-label="More reactions" @click="$emit('more')"><SvgIcon name="plus" type="line" classes="size-6"></SvgIcon></button>
                    </div>
                    <div class="message-context-actions min-h-0 overflow-y-auto rounded-2xl border border-bord-pr bg-bg-pr py-1 shadow-2xl">
                        <button v-for="action in actions" :key="action.key" type="button" class="flex min-h-12 w-full items-center gap-3 px-4 py-2 text-left text-par-m hover:bg-fill-qt" :class="action.itemColor || 'text-lab-pr'" :disabled="action.disabled" @click="select(action)">
                            <SvgIcon :name="action.iconName" :type="action.iconType || 'line'" classes="size-5 shrink-0"></SvgIcon><span>{{ action.textLabel }}</span>
                        </button>
                    </div>
                </div>
            </Transition>
        </div>
    </Teleport>
</template>

<script>
import { defineComponent, computed, onMounted, onBeforeUnmount, ref, watch, nextTick } from 'vue';
const quickReactions = [
    { id: '2764-fe0f', emoji: '❤️', label: 'Love' }, { id: '1f602', emoji: '😂', label: 'Haha' },
    { id: '1f62e', emoji: '😮', label: 'Wow' }, { id: '1f622', emoji: '😢', label: 'Sad' },
    { id: '1f621', emoji: '😡', label: 'Angry' }, { id: '1f44d', emoji: '👍', label: 'Like' }
];
let activeClose = null;
export default defineComponent({
    props: { open: Boolean, actions: { type: Array, default: () => [] }, anchor: { type: Object, default: null }, showReactions: { type: Boolean, default: true }, align: { type: String, default: 'start' } },
    emits: ['close', 'action', 'reaction', 'more'],
    setup(props, { emit }) {
        const close = () => emit('close');
        const viewportVersion = ref(0);
        const panel = ref(null);
        const panelHeight = ref(0);
        const observer = typeof ResizeObserver === 'function' ? new ResizeObserver(() => {
            panelHeight.value = panel.value?.offsetHeight || 0;
        }) : null;
        const refreshViewport = () => { viewportVersion.value++; };
        watch(() => props.open, async (isOpen) => {
            if (isOpen) {
                if (activeClose && activeClose !== close) activeClose();
                activeClose = close;
                window.getSelection()?.removeAllRanges();
                await nextTick();
                observer?.disconnect();
                if (panel.value) {
                    panelHeight.value = panel.value.offsetHeight;
                    observer?.observe(panel.value);
                }
            } else if (activeClose === close) activeClose = null;
        }, { immediate: true });
        const onKey = (event) => { if (event.key === 'Escape' && props.open) close(); };
        onMounted(() => {
            window.addEventListener('keydown', onKey);
            window.addEventListener('resize', refreshViewport, { passive: true });
            window.visualViewport?.addEventListener('resize', refreshViewport, { passive: true });
            window.visualViewport?.addEventListener('scroll', refreshViewport, { passive: true });
        });
        onBeforeUnmount(() => {
            window.removeEventListener('keydown', onKey);
            window.removeEventListener('resize', refreshViewport);
            window.visualViewport?.removeEventListener('resize', refreshViewport);
            window.visualViewport?.removeEventListener('scroll', refreshViewport);
            observer?.disconnect();
            if (activeClose === close) activeClose = null;
        });
        const position = computed(() => {
            viewportVersion.value;
            const rect = props.anchor;
            const viewport = window.visualViewport;
            const leftEdge = viewport?.offsetLeft || 0;
            const topEdge = viewport?.offsetTop || 0;
            const width = Math.min(320, (viewport?.width || window.innerWidth) - 24);
            const height = Math.min(window.innerHeight, viewport?.height || window.innerHeight);
            const bottom = topEdge + height - 12;
            const availableHeight = Math.max(0, height - 24);
            const menuHeight = Math.min(panelHeight.value || (props.actions.length * 48 + 72), availableHeight);
            const preferredLeft = rect ? (props.align === 'end' ? rect.right - width : rect.left) : leftEdge + (window.innerWidth - width) / 2;
            const x = Math.max(leftEdge + 12, Math.min(preferredLeft, leftEdge + (viewport?.width || window.innerWidth) - width - 12));
            const below = rect ? rect.bottom + 10 : topEdge + (height - menuHeight) / 2;
            const above = rect ? rect.top - menuHeight - 10 : below;
            const top = below + menuHeight <= bottom ? below : above;
            return { left: `${x}px`, top: `${Math.max(topEdge + 12, Math.min(top, bottom - menuHeight))}px`,
                width: `${width}px`, maxHeight: `${availableHeight}px` };
        });
        return { panel, close, position, quickReactions, openMoreReactions: () => emit('more'), select: (action) => { if (!action.disabled) emit('action', action.key); }, selectReaction: (id) => emit('reaction', id) };
    }
});
</script>

<style scoped>
.message-context-overlay { user-select: none; -webkit-user-select: none; -webkit-touch-callout: none; }
.message-context-panel { box-sizing: border-box; }
.message-context-actions { overscroll-behavior: contain; }
.message-context-reactions > button { min-width: 0; flex: 1 1 0; }

.long-context-enter-active,.long-context-leave-active{transition:opacity 150ms ease,transform 150ms ease}.long-context-enter-from,.long-context-leave-to{opacity:0;transform:scale(.96)}
@media(prefers-reduced-motion:reduce){.long-context-enter-active,.long-context-leave-active{transition:none}}
</style>
