<template>
    <Teleport to="body">
        <div ref="overlay" class="reaction-people-overlay text-lab-pr" :style="viewportStyle" @click.self="close" @keydown="keydown" @pointerdown.stop @touchstart.stop @contextmenu.prevent>
            <section ref="dialog" class="reaction-people-dialog bg-bg-pr border border-bord-pr" role="dialog" aria-modal="true" aria-labelledby="reaction-people-title" tabindex="-1">
                <header class="reaction-people-header border-b border-bord-pr">
                    <div class="flex items-center justify-between gap-3">
                        <h2 id="reaction-people-title" class="text-par-l font-semibold">{{ tr('labels.reaction_people.title') }}</h2>
                        <button type="button" class="reaction-people-close rounded-full hover:bg-fill-sc" :aria-label="tr('labels.close')" @click="close"><SvgIcon name="x" type="solid" classes="size-6" /></button>
                    </div>
                    <p class="text-par-s text-lab-sc" aria-live="polite">{{ tr('labels.reaction_people.people', { count: meta.people_count }) }}</p>
                    <p v-if="meta.test_count" class="text-par-s text-lab-sc">{{ tr('labels.test_reaction_count', { formatted: meta.test_count.toLocaleString() }, meta.test_count) }}</p>
                    <label class="reaction-people-search bg-fill-sc border border-bord-pr">
                        <SvgIcon name="search-lg" type="solid" classes="size-5 shrink-0" />
                        <input v-model="search" type="search" maxlength="100" autocomplete="off" :placeholder="tr('labels.reaction_people.search')" :aria-label="tr('labels.reaction_people.search')" />
                    </label>
                    <div class="reaction-people-filters" role="group" :aria-label="tr('labels.reaction_people.filter')">
                        <button type="button" class="border border-bord-pr rounded-full px-3 py-2 shrink-0" :class="!reaction ? 'bg-fill-pr' : 'bg-bg-pr'" :aria-pressed="!reaction" @click="reaction = ''">{{ tr('labels.reaction_people.all') }}</button>
                        <button v-for="item in meta.reactions" :key="item.unified_id" type="button" class="inline-flex gap-2 items-center border border-bord-pr rounded-full px-3 py-2 shrink-0" :class="reaction === item.unified_id ? 'bg-fill-pr' : 'bg-bg-pr'" :aria-pressed="reaction === item.unified_id" :aria-label="`${item.unified_id}: ${item.total}`" @click="reaction = item.unified_id">
                            <img :src="item.image_url" class="size-5" alt="" />{{ item.total.toLocaleString() }}
                        </button>
                    </div>
                </header>
                <div ref="scroller" class="reaction-people-scroll" :aria-busy="loading" @scroll.passive="onScroll">
                    <ul class="reaction-people-rows">
                        <li v-for="person in people" :key="person.id" class="reaction-people-row">
                            <button type="button" class="reaction-people-avatar" :aria-label="person.story ? tr('labels.reaction_people.story', { name: person.name }) : person.name" @click="openPerson(person, true)">
                                <StoryRailAvatar :src="person.avatar_url" :ring="person.story ? (person.story.is_seen ? 'seen' : 'unseen') : ''" loading="lazy" class="size-full" />
                            </button>
                            <button type="button" class="reaction-people-identity text-start" @click="openPerson(person)">
                                <span class="flex min-w-0 items-center gap-1"><span class="reaction-people-name font-semibold">{{ person.name }}</span><SvgIcon v-if="person.verified" name="check-verified-02" type="line" classes="size-4 shrink-0 text-brand-900" /></span>
                                <span class="block text-par-s text-lab-sc break-words">@{{ person.username }}</span>
                                <span class="flex gap-1 mt-1"><img v-for="id in person.reactions" :key="id" :src="reactionImage(id)" :alt="id" class="size-4" /></span>
                            </button>
                            <div class="reaction-people-action">
                                <PrimaryPillButton v-if="canMessage(person)" button-size="sm" button-role="stroked" :button-text="tr('labels.message')" :loading="sending === person.id" :is-disabled="Boolean(sending)" @click="message(person)" />
                                <FollowPillButton v-else-if="person.permissions.can_follow" :followable-id="person.id" :relationship="person.relationship" button-size="sm" />
                            </div>
                        </li>
                    </ul>
                    <p v-if="loading" class="reaction-people-status text-lab-sc" role="status">{{ tr('labels.reaction_people.loading') }}</p>
                    <div v-else-if="error" class="reaction-people-status" role="alert"><p>{{ error }}</p><button type="button" class="mt-3 rounded-full border border-bord-pr px-4 py-3" @click="load(Boolean(people.length))">{{ tr('labels.reaction_people.retry') }}</button></div>
                    <p v-else-if="!people.length" class="reaction-people-status text-lab-sc" role="status">{{ tr(search ? 'labels.reaction_people.no_results' : 'labels.reaction_people.empty') }}</p>
                    <button v-else-if="meta.next_cursor" type="button" class="reaction-people-status w-full" @click="load(true)">{{ tr('labels.reaction_people.more') }}</button>
                </div>
            </section>
        </div>
    </Teleport>
</template>

<script setup>
import { computed, getCurrentInstance, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
import { getFollowState } from '@/kernel/services/follows/state.js';
import { reactionImageUrl } from '@/kernel/services/reactions/story-optimistic.js';
import { registerNativeBackHandler } from '@M/core/services/native-back/index.js';
import StoryRailAvatar from '@/kernel/vue/components/story/StoryRailAvatar.vue';
import FollowPillButton from '@M/components/inter-ui/buttons/follows/FollowPillButton.vue';
import PrimaryPillButton from '@M/components/inter-ui/buttons/PrimaryPillButton.vue';

const props = defineProps({ postHash: { type: String, required: true }, initialReaction: { type: String, default: '' } });
const emit = defineEmits(['close']);
const router = useRouter();
const fallbackLabels = {"open": "See who reacted", "title": "Reactions", "people": "{count} people", "search": "Search name or username", "filter": "Filter reactions", "all": "All", "story": "View {name}’s story", "loading": "Loading reactions…", "retry": "Try again", "no_results": "No matching people found.", "empty": "No reactions yet.", "more": "Load more", "unavailable": "This reaction list is unavailable.", "failed": "Could not load reactions. Please try again.", "message_failed": "Could not open this conversation."};
const instance = getCurrentInstance();
const tr = (key, values = {}, count) => {
    const translated = instance.proxy.$t(key, values, count);
    if (translated !== key) return translated;
    let fallback = fallbackLabels[key.replace('labels.reaction_people.', '')] || key;
    for (const [name, value] of Object.entries(values)) fallback = fallback.replace(`{${name}}`, value);
    return fallback;
};
const people = ref([]), search = ref(''), reaction = ref(props.initialReaction), loading = ref(false), error = ref(''), sending = ref(0);
const meta = ref({ people_count: 0, test_count: 0, reactions: [], next_cursor: null });
const dialog = ref(null), overlay = ref(null), scroller = ref(null), viewport = ref({});
const viewportStyle = computed(() => viewport.value);
const previousFocus = document.activeElement;
let request = null, messageRequest = null, sequence = 0, timer, unregisterBack, closed = false;
const reactionImage = reactionImageUrl;
const canMessage = (person) => getFollowState(person.id, person.relationship).following && person.permissions.can_message;
const updateViewport = () => {
    const vv = window.visualViewport;
    viewport.value = { height: `${vv?.height || window.innerHeight}px`, top: `${vv?.offsetTop || 0}px` };
};
const close = () => { if (!closed) { closed = true; emit('close'); } };

async function load(append = false) {
    if (closed || (append && (loading.value || !meta.value.next_cursor))) return;
    request?.abort();
    const controller = request = new AbortController(), ticket = ++sequence;
    loading.value = true; error.value = '';
    try {
        const response = await colibriAPI().userTimeline().withSignal(controller.signal).withTimeout(15000).params({
            q: search.value.trim(), reaction: reaction.value || undefined, limit: 30,
            cursor: append ? meta.value.next_cursor : undefined,
        }).getFrom(`post/${encodeURIComponent(props.postHash)}/reactions`);
        if (ticket !== sequence || closed) return;
        const payload = response.data;
        people.value = append ? [...new Map([...people.value, ...payload.data].map(p => [p.id, p])).values()] : payload.data;
        meta.value = payload.meta;
        for (const person of payload.data) getFollowState(person.id, person.relationship);
    } catch (err) {
        if (!controller.signal.aborted && ticket === sequence) error.value = err.response?.status === 404
            ? tr('labels.reaction_people.unavailable') : tr('labels.reaction_people.failed');
    } finally {
        if (ticket === sequence) loading.value = false;
    }
}
function reset() {
    request?.abort(); ++sequence; clearTimeout(timer);
    people.value = []; meta.value.next_cursor = null; error.value = ''; loading.value = true;
    if (scroller.value) scroller.value.scrollTop = 0;
    timer = setTimeout(() => load(), 250);
}
watch([search, reaction], reset);
function onScroll() {
    const el = scroller.value;
    if (el && el.scrollHeight - el.scrollTop - el.clientHeight < 180) load(true);
}
function openPerson(person, avatar = false) {
    const story = person.story;
    if (avatar && story && story.expires_at * 1000 > Date.now()) {
        router.push({ name: 'stories_index', params: { story_uuid: story.uuid } });
    } else router.push({ name: 'profile_index', params: { id: person.username } });
    close();
}
async function message(person) {
    if (sending.value || !canMessage(person)) return;
    sending.value = person.id;
    const controller = messageRequest = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 15000);
    try {
        const response = await colibriAPI().messenger().withSignal(controller.signal).with({ user_id: person.id }).sendTo('chats/create');
        if (!response.data.data?.chat_id) throw new Error('Chat unavailable');
        await router.push({ name: 'messenger_chat', params: { chat_id: response.data.data.chat_id } });
        close();
    } catch (err) {
        if (!closed) toastError(err.response?.data?.message || tr('labels.reaction_people.message_failed'));
    } finally { clearTimeout(timeout); sending.value = 0; }
}
async function followChanged(event) {
    // Refresh only the affected permission; keep loaded pages and scroll position.
    const person = people.value.find(p => p.id === Number(event.detail?.userId));
    if (!person) return;
    try {
        const response = await colibriAPI().userTimeline().params({ user_id: person.id }).getFrom(`post/${encodeURIComponent(props.postHash)}/reactions`);
        const updated = response.data.data.find(p => p.id === person.id);
        if (updated && !closed) Object.assign(person, updated);
    } catch { /* Chat creation still rechecks permission if a refresh fails. */ }
}
function keydown(event) {
    if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); close(); }
    if (event.key !== 'Tab') return;
    const items = [...dialog.value.querySelectorAll('button:not(:disabled), input, a[href]')].filter(el => el.getClientRects().length);
    if (!items.length) { event.preventDefault(); return; }
    const first = items[0], last = items.at(-1);
    if (event.shiftKey && (document.activeElement === first || document.activeElement === dialog.value)) { event.preventDefault(); last.focus(); }
    else if (!event.shiftKey && (document.activeElement === last || document.activeElement === dialog.value)) { event.preventDefault(); first.focus(); }
}
onMounted(() => {
    freezeScroll(); updateViewport();
    window.dispatchEvent(new CustomEvent('zulors:reaction-people-visibility', { detail: { open: true } }));
    window.addEventListener('resize', updateViewport);
    window.visualViewport?.addEventListener('resize', updateViewport);
    window.visualViewport?.addEventListener('scroll', updateViewport);
    window.addEventListener('zulors:follow-state-changed', followChanged);
    unregisterBack = registerNativeBackHandler(() => { close(); return true; });
    nextTick(() => dialog.value?.focus());
    load();
});
onUnmounted(() => {
    closed = true; ++sequence; request?.abort(); messageRequest?.abort(); clearTimeout(timer);
    unregisterBack?.(); unfreezeScroll();
    window.dispatchEvent(new CustomEvent('zulors:reaction-people-visibility', { detail: { open: false } }));
    window.removeEventListener('resize', updateViewport);
    window.visualViewport?.removeEventListener('resize', updateViewport);
    window.visualViewport?.removeEventListener('scroll', updateViewport);
    window.removeEventListener('zulors:follow-state-changed', followChanged);
    if (previousFocus?.isConnected) previousFocus.focus({ preventScroll: true });
});
</script>

<style scoped>
.reaction-people-overlay { position:fixed; inset-inline:0; z-index:110; display:flex; align-items:flex-end; justify-content:center; background:rgb(0 0 0 / .55); overscroll-behavior:none; padding-top:max(12px,env(safe-area-inset-top,0px)); }
.reaction-people-dialog { width:100%; max-height:100%; height:min(85%,760px); display:flex; flex-direction:column; min-height:0; overflow:hidden; border-radius:24px 24px 0 0; padding-bottom:var(--mobile-safe-bottom,env(safe-area-inset-bottom,0px)); animation:reaction-people-enter .15s ease-out; }
.reaction-people-header { flex-shrink:0; padding:12px 16px; display:grid; gap:10px; max-height:70%; min-height:0; overflow:auto; }
.reaction-people-close { display:grid; place-items:center; width:44px; height:44px; flex-shrink:0; }
.reaction-people-search { display:flex; align-items:center; gap:10px; border-radius:14px; padding:10px 12px; min-width:0; }
.reaction-people-search input { width:100%; min-width:0; background:transparent; border:0; outline:0; font-size:16px; line-height:1.5; color:inherit; resize:none; }
.reaction-people-filters { display:flex; gap:8px; overflow-x:auto; padding-bottom:2px; }
.reaction-people-scroll { flex:1; min-height:0; overflow:auto; overscroll-behavior:contain; touch-action:pan-y; }
.reaction-people-rows { margin:0; padding:8px 16px; list-style:none; }
.reaction-people-row { display:flex; align-items:center; gap:12px; padding:10px 0; }
.reaction-people-avatar { width:48px; height:48px; flex-shrink:0; border-radius:50%; overflow:hidden; }
.reaction-people-identity { flex:1; min-width:0; }
.reaction-people-name { overflow-wrap:anywhere; }
.reaction-people-action { flex-shrink:0; max-width:42%; }
.reaction-people-action :deep(button) { max-width:100%; min-height:44px; }
.reaction-people-action :deep(button span) { white-space:normal; overflow-wrap:anywhere; }
.reaction-people-status { padding:24px 16px; text-align:center; }
@media (max-height:520px) { .reaction-people-dialog { height:100%; } .reaction-people-header { gap:6px; padding:8px 12px; } }
@media (min-width:1024px) { .reaction-people-overlay { align-items:center; padding:24px; } .reaction-people-dialog { max-width:520px; border-radius:24px; height:min(760px,100%); } }
@media (prefers-reduced-motion:reduce) { .reaction-people-dialog { animation:none; } }
@keyframes reaction-people-enter { from { transform:translateY(16px); opacity:0; } to { transform:translateY(0); opacity:1; } }
</style>
