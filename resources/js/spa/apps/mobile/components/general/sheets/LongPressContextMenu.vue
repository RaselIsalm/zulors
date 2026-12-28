<template>
    <Teleport to="body">
        <div v-if="open" class="fixed inset-0 z-[100]" @click.self="close" @keydown.esc.stop.prevent="close" tabindex="-1">
            <div class="absolute inset-0 bg-black/45" @click="close"></div>
            <Transition name="long-context">
                <div v-if="open" class="fixed z-[101] w-[min(320px,calc(100vw-24px))]" :style="position" @click.stop>
                    <div v-if="showReactions" class="mb-2 flex items-center justify-between gap-0.5 rounded-full border border-bord-pr bg-bg-pr px-2 py-1.5 shadow-xl">
                        <button v-for="reaction in quickReactions" :key="reaction.id" type="button" v-longpress:500="openMoreReactions" class="flex size-9 shrink-0 items-center justify-center rounded-full text-[23px] hover:bg-fill-qt active:scale-90" :aria-label="reaction.label" @click="selectReaction(reaction.id)">{{ reaction.emoji }}</button>
                        <button type="button" class="flex size-9 shrink-0 items-center justify-center rounded-full text-lab-sc hover:bg-fill-qt" aria-label="More reactions" @click="$emit('more')"><SvgIcon name="plus" type="line" classes="size-6"></SvgIcon></button>
                    </div>
                    <div class="max-h-[min(55vh,420px)] overflow-y-auto rounded-2xl border border-bord-pr bg-bg-pr py-1 shadow-2xl">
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
import { defineComponent, computed, onMounted, onBeforeUnmount, ref, watch } from 'vue';
const quickReactions = [
    { id: '2764-fe0f', emoji: '❤️', label: 'Love' }, { id: '1f602', emoji: '😂', label: 'Haha' },
    { id: '1f62e', emoji: '😮', label: 'Wow' }, { id: '1f622', emoji: '😢', label: 'Sad' },
    { id: '1f621', emoji: '😡', label: 'Angry' }, { id: '1f44d', emoji: '👍', label: 'Like' }
];
let activeClose = null;
export default defineComponent({
    props: { open: Boolean, actions: { type: Array, default: () => [] }, anchor: { type: Object, default: null }, showReactions: { type: Boolean, default: true } },
    emits: ['close', 'action', 'reaction', 'more'],
    setup(props, { emit }) {
        const close = () => emit('close');
        const viewportVersion = ref(0);
        const refreshViewport = () => { viewportVersion.value++; };
        watch(() => props.open, (isOpen) => {
            if (isOpen) {
                if (activeClose && activeClose !== close) activeClose();
                activeClose = close;
            } else if (activeClose === close) activeClose = null;
        }, { immediate: true });
        const onKey = (event) => { if (event.key === 'Escape' && props.open) close(); };
        onMounted(() => {
            window.addEventListener('keydown', onKey);
            window.addEventListener('resize', refreshViewport, { passive: true });
            window.visualViewport?.addEventListener('resize', refreshViewport, { passive: true });
        });
        onBeforeUnmount(() => {
            window.removeEventListener('keydown', onKey);
            window.removeEventListener('resize', refreshViewport);
            window.visualViewport?.removeEventListener('resize', refreshViewport);
            if (activeClose === close) activeClose = null;
        });
        const position = computed(() => {
            viewportVersion.value;
            const rect = props.anchor;
            const width = Math.min(320, window.innerWidth - 24);
            const x = rect ? Math.max(12, Math.min(rect.left, window.innerWidth - width - 12)) : (window.innerWidth - width) / 2;
            const actionHeight = Math.min(props.actions.length * 48 + 8, Math.min(420, window.innerHeight * 0.55));
            const menuHeight = Math.min(window.innerHeight - 24, actionHeight + (props.showReactions ? 64 : 0) + 8);
            const topRoom = rect?.top ?? (window.innerHeight - menuHeight) / 2;
            const bottomEdge = rect?.bottom ?? topRoom + menuHeight;
            const below = bottomEdge + 10;
            const above = topRoom - menuHeight - 10;
            const top = below + menuHeight <= window.innerHeight - 12 || above < 12 ? below : above;
            return { left: `${x}px`, top: `${Math.max(12, Math.min(top, window.innerHeight - menuHeight - 12))}px` };
        });
        return { close, position, quickReactions, openMoreReactions: () => emit('more'), select: (action) => { if (!action.disabled) emit('action', action.key); }, selectReaction: (id) => emit('reaction', id) };
    }
});
</script>

<style scoped>
.long-context-enter-active,.long-context-leave-active{transition:opacity 150ms ease,transform 150ms ease}.long-context-enter-from,.long-context-leave-to{opacity:0;transform:scale(.96)}
@media(prefers-reduced-motion:reduce){.long-context-enter-active,.long-context-leave-active{transition:none}}
</style>
