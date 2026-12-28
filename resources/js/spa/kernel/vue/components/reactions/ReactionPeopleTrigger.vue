<template>
    <button v-if="enabled" ref="triggerButton" type="button" class="reaction-people-trigger min-h-11 min-w-11 rounded-full px-1.5 py-2 text-inherit focus-visible:outline focus-visible:outline-2 focus-visible:outline-brand-900" :aria-label="$t('labels.reaction_people.open')" :aria-expanded="open" aria-haspopup="dialog" v-longpress:350="openList" @click.stop="openList" @pointerenter="warmList" @focus="warmList" @pointerdown.stop="warmList" @touchstart.stop="warmList">
        <slot />
    </button>
    <span v-else><slot /></span>
    <Teleport to="body"><div v-if="open && !listReady" class="reaction-people-pending text-lab-pr" @click.self="open = false" @keydown.esc.stop="open = false">
        <section class="bg-bg-pr border border-bord-pr" role="dialog" aria-modal="true" :aria-label="$t('labels.reactions')">
            <header><strong>{{ $t('labels.reactions') }}</strong><button ref="pendingClose" type="button" :aria-label="$t('labels.close')" @click="open = false"><SvgIcon name="x" type="solid" classes="size-6" /></button></header>
            <p role="status">{{ $t(chunkError ? 'labels.failed' : 'labels.loading') }}</p>
            <button v-if="chunkError" type="button" class="w-full" @click="retryChunk">{{ $t('labels.retry') }}</button>
        </section>
    </div></Teleport>
    <ReactionPeopleList v-if="open" :post-hash="postHash" :initial-reaction="reaction" @close="open = false" />
</template>

<script setup>
import { defineAsyncComponent, nextTick, onUnmounted, ref, watch } from 'vue';
import { registerNativeBackHandler } from '@M/core/services/native-back/index.js';
defineProps({ postHash: { type: String, required: true }, reaction: { type: String, default: '' } });
const open = ref(false);
const listReady = ref(false);
const chunkError = ref(false), pendingClose = ref(null), triggerButton = ref(null);
const enabled = embedder('config.reaction_people_enabled') !== false;
let pendingList;
const loadList = () => pendingList ||= import('./ReactionPeopleList.vue').catch(error => { pendingList = null; throw error; });
const warmList = () => { loadList().catch(() => {}); };
let retryChunk = () => {}, unregisterBack;
const openList = () => { if (chunkError.value) retryChunk(); open.value = true; };
const ReactionPeopleList = defineAsyncComponent({
    loader: async () => {
        const component = await loadList();
        listReady.value = true;
        return component;
    },
    onError(error, retry) {
        chunkError.value = true;
        retryChunk = () => { chunkError.value = false; retry(); };
    },
});
const visibilityChanged = isOpen => {
    if (isOpen) freezeScroll(); else unfreezeScroll();
    window.dispatchEvent(new CustomEvent('zulors:reaction-people-visibility', { detail: { open: isOpen } }));
};
watch(open, visibilityChanged);
watch([open, listReady], ([isOpen, ready], [wasOpen]) => {
    unregisterBack?.();
    unregisterBack = isOpen && !ready ? registerNativeBackHandler(() => { open.value = false; return true; }) : null;
    if (isOpen && !ready) nextTick(() => pendingClose.value?.focus({ preventScroll: true }));
    if (!isOpen && wasOpen) nextTick(() => triggerButton.value?.isConnected && triggerButton.value.focus({ preventScroll: true }));
});
onUnmounted(() => { unregisterBack?.(); if (open.value) visibilityChanged(false); });
</script>

<style scoped>
.reaction-people-pending { position:fixed; inset:0; z-index:110; display:flex; align-items:flex-end; justify-content:center; background:rgb(0 0 0 / .55); overscroll-behavior:none; touch-action:none; }
.reaction-people-pending section { width:100%; max-height:100%; padding:16px; border-radius:24px 24px 0 0; }
.reaction-people-pending header { display:flex; align-items:center; justify-content:space-between; gap:12px; }
.reaction-people-pending header button { display:grid; place-items:center; width:44px; height:44px; flex-shrink:0; }
.reaction-people-pending p { padding:24px 0 max(24px,var(--mobile-safe-bottom,env(safe-area-inset-bottom,0px))); text-align:center; }
@media(min-width:1024px) { .reaction-people-pending { align-items:center; padding:24px; } .reaction-people-pending section { max-width:520px; border-radius:24px; } }
</style>
