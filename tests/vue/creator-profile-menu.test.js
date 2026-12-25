import { describe, it, expect, vi } from 'vitest';
import { createSSRApp, defineComponent, h, provide, ref } from 'vue';
import { renderToString } from '@vue/server-renderer';
import { createRouter, createMemoryHistory } from 'vue-router';

vi.mock('@M/store/relations/relations.store.js', () => ({ useRelationsStore: () => ({}) }));
vi.mock('@/kernel/events/bus/index.js', () => ({ colibriEventBus: { emit: vi.fn() } }));
vi.mock('@/kernel/services/api-client/native/index.js', () => ({ colibriAPI: () => ({}) }));
// Keep the real profile controller/template and router. Shell components only
// render their slots; their layout and native-back behavior are outside this test.
vi.mock('@M/components/general/sheets/ActionSheet.vue', async () => {
    const { h } = await import('vue');
    return { default: { render() { return h('div', this.$slots.default?.()); } } };
});
vi.mock('@M/components/general/sheets/ActionSheetGroup.vue', async () => {
    const { h } = await import('vue');
    return { default: { render() { return h('div', this.$slots.default?.()); } } };
});
vi.mock('@M/components/general/sheets/ActionSheetItem.vue', async () => {
    const { h } = await import('vue');
    return { default: { props: ['textLabel'], render() { return h('span', this.textLabel); } } };
});
vi.mock('@M/components/general/dropdowns/DropdownButton.vue', () => ({ default: { render: () => null } }));
vi.mock('@M/components/layout/parts/NotificationsButton.vue', () => ({ default: { render: () => null } }));
vi.mock('@M/components/inter-ui/buttons/PrimaryIconButton.vue', () => ({ default: { render: () => null } }));
vi.mock('@M/views/profile/parts/controls/ProfileEditor.vue', () => ({ default: { render: () => null } }));
vi.mock('@D/store/relations/relations.store.js', () => ({ useRelationsStore: () => ({}) }));
vi.mock('@D/store/chats/chat.store.js', () => ({ useChatStore: () => ({ primeChatDataFromInbox: vi.fn() }) }));
vi.mock('@D/components/inter-ui/buttons/follows/FollowPillButton.vue', () => ({ default: { render: () => null } }));
vi.mock('@D/components/inter-ui/buttons/PrimaryPillButton.vue', () => ({ default: { render: () => null } }));
vi.mock('@D/components/general/dropdowns/parts/DropdownButton.vue', () => ({ default: { render: () => null } }));
vi.mock('@D/components/general/dropdowns/parts/DropdownMenu.vue', async () => {
    const { h } = await import('vue');
    return { default: { render() { return h('div', this.$slots.default?.()); } } };
});
vi.mock('@D/components/general/dropdowns/parts/DropdownMenuItem.vue', async () => {
    const { h } = await import('vue');
    return { default: { props: ['textLabel'], render() { return h('span', this.textLabel); } } };
});
vi.mock('@D/views/profile/parts/modals/ProfileEditModal.vue', () => ({ default: { render: () => null } }));
import ProfileControls from '../../resources/js/spa/apps/mobile/views/profile/parts/controls/ProfileControls.vue';
import DesktopProfileControls from '../../resources/js/spa/apps/desktop/views/profile/parts/controls/ProfileControls.vue';

async function renderMenu(owner = true) {
    const router = createRouter({ history: createMemoryHistory(), routes: [
        { path: '/creator', name: 'creator_dashboard', component: { render: () => null } },
        { path: '/profile/:id/info', name: 'profile_info', component: { render: () => null } },
        { path: '/settings', name: 'settings_navigator', component: { render: () => null } },
    ] });
    await router.push('/creator');
    const Subject = defineComponent({ ...ProfileControls, async setup() {
        const bindings = ProfileControls.setup();
        bindings.state.mainMenu.open();
        await Promise.resolve();
        await Promise.resolve();
        return bindings;
    } });
    const app = createSSRApp({ setup() {
        provide('profileData', ref({ id: 1, username: 'creator', meta: {
            is_owner: owner, permissions: {}, relationship: { muting: {}, block: {} },
        } }));
        return () => h(Subject);
    } });
    app.use(router);
    app.config.globalProperties.$t = key => key;
    app.config.globalProperties.$config = () => false;
    app.config.globalProperties.$getRoute = () => '/business';
    const warnings = [];
    app.config.warnHandler = message => warnings.push(message);
    const html = await renderToString(app);
    expect(warnings.filter(message => message.includes('not defined'))).toEqual([]);
    return html;
}

async function renderDesktopMenu(owner = true) {
    const router = createRouter({ history: createMemoryHistory(), routes: [
        { path: '/creator', name: 'creator_dashboard', component: { render: () => null } },
        { path: '/profile/:id/info', name: 'profile_info', component: { render: () => null } },
    ] });
    await router.push('/creator');
    const Subject = defineComponent({ ...DesktopProfileControls, setup() {
        const bindings = DesktopProfileControls.setup();
        bindings.toggleMainDropdown();
        return bindings;
    } });
    const app = createSSRApp({ setup() {
        provide('profileData', ref({ id: 1, username: 'creator', profile_url: '/@creator', meta: {
            is_owner: owner, permissions: {}, relationship: { follow: {}, muting: {}, block: {} },
        } }));
        return () => h(Subject);
    } });
    app.use(router);
    app.config.globalProperties.$t = key => key;
    app.directive('outside-click', { getSSRProps: () => ({}) });
    app.component('Border', { render: () => null });
    const html = await renderToString(app);
    return html;
}

describe('Mobile Creator Dashboard profile entry', () => {
    it('renders for the current profile owner without checking monetization eligibility', async () => {
        const html = await renderMenu();
        expect(html).toContain('href="/creator"');
        expect(html).toContain('creator.dashboard_entry');
    });
    it('keeps the private dashboard entry off another user’s profile', async () => {
        expect(await renderMenu(false)).not.toContain('href="/creator"');
    });
});

describe('Desktop Creator Dashboard profile entry', () => {
    it('renders for the current profile owner without checking monetization eligibility', async () => {
        const html = await renderDesktopMenu();
        expect(html).toContain('href="/creator"');
        expect(html).toContain('creator.dashboard_entry');
    });
    it('keeps the private dashboard entry off another user’s profile', async () => {
        expect(await renderDesktopMenu(false)).not.toContain('href="/creator"');
    });
});
