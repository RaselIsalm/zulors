import { createApp, h, ref } from 'vue';
import { createMemoryHistory, createRouter } from 'vue-router';
import ReactionsViewer from '@/kernel/vue/components/reactions/ReactionsViewer.vue';
import SvgIcon from '@/kernel/vue/components/icons/SvgIcon.vue';
import ReactionPeopleTrigger from '@/kernel/vue/components/reactions/ReactionPeopleTrigger.vue';
import longpress from '@/kernel/vue/directives/long.press.js';
import { getFollowState } from '@/kernel/services/follows/state.js';

const labels = {
    open: 'See who reacted', title: 'Reactions', people: '{count} people', search: 'Search name or username', filter: 'Filter reactions',
    all: 'All', story: 'View {name} story', loading: 'Loading reactions…', retry: 'Try again', no_results: 'No matching people found.',
    empty: 'No reactions yet.', more: 'Load more', unavailable: 'Unavailable', failed: 'Could not load reactions.', message_failed: 'Could not open conversation.',
};
const translate = (key, args = {}) => {
    let text = labels[key.replace('labels.reaction_people.', '')] || ({ 'labels.close': 'Close', 'labels.loading': 'Loading', 'labels.reactions': 'Reactions', 'labels.message': 'Message', 'labels.follow_button': 'Follow', 'labels.unfollow_button': 'Following', 'labels.follow_requested_button': 'Requested', 'labels.test_reaction_count': '{formatted} test reactions' }[key]) || key;
    for (const [name, value] of Object.entries(args)) text = text.replace(`{${name}}`, value);
    return text;
};
window.__t = translate;
const router = createRouter({ history: createMemoryHistory(), routes: [
    { path: '/', component: { render: () => null }, name: 'home_index' },
    { path: '/@:id', component: { render: () => null }, name: 'profile_index' },
    { path: '/stories/:story_uuid', component: { render: () => null }, name: 'stories_index' },
    { path: '/messenger/c/:chat_id', component: { render: () => null }, name: 'messenger_chat' },
] });
window.fixtureErrors = []; window.reactionToggles = 0; window.reactionPickerOpens = 0; window.visibilityEvents = [];
// A fresh list response must replace relationship state cached on another page.
getFollowState(3, { following: false, observed_at: 1 });
window.addEventListener('zulors:reaction-people-visibility', event => window.visibilityEvents.push(event.detail.open));
router.afterEach(to => { window.fixtureRoute = to.fullPath; });
const app = createApp({ setup() {
    const reactions = ref([{unified_id: '1f44d', image_url: '/emoji/1f44d.png', total: 65, has_reacted: false}]);
    return () => h('main', { style: 'padding:16px' }, [
        h(ReactionsViewer, { postHash: 'fixture', reactions: reactions.value, onAdd: () => window.reactionToggles++, onMore: () => window.reactionPickerOpens++ }),
        h('div', {class:'reel-trigger'}, [h(ReactionPeopleTrigger, { postHash: 'fixture' }, { default: () => '65' })]),
    ]);
} });
app.use(router); app.config.globalProperties.$t = translate;
app.component('SvgIcon', SvgIcon);
app.directive('longpress', longpress); app.config.errorHandler = e => window.fixtureErrors.push(e.message);
app.mount('#app');
