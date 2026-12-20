import { describe, it, expect, vi } from 'vitest';
import { createSSRApp, defineComponent, h, provide, ref } from 'vue';
import { renderToString } from '@vue/server-renderer';
import { createRouter, createMemoryHistory } from 'vue-router';

const api = vi.hoisted(() => ({ status: {}, getFrom: vi.fn() }));
vi.mock('@/kernel/services/api-client/native/index.js', () => ({
    colibriAPI: () => ({ creator: () => ({ getFrom: api.getFrom }) }),
}));
vi.mock('@M/store/relations/relations.store.js', () => ({ useRelationsStore: () => ({}) }));
vi.mock('@/kernel/events/bus/index.js', () => ({ colibriEventBus: { emit: vi.fn() } }));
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
import ProfileControls from '../../resources/js/spa/apps/mobile/views/profile/parts/controls/ProfileControls.vue';

async function renderMenu(status, owner = true) {
    api.getFrom.mockReset().mockResolvedValue({ data: { data: status } });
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

describe('Mobile profile monetization entry', () => {
    it.each([
        [{ can_apply: true, application: null }, 'creator.apply'],
        [{ can_apply: false, application: { status: 'pending' } }, 'creator.application'],
        [{ can_apply: false, application: { status: 'approved' } }, 'creator.dashboard_entry'],
    ])('renders the eligible/application entry and its Creator link', async (status, label) => {
        const html = await renderMenu(status);
        expect(html).toContain('href="/creator"');
        expect(html).toContain(label);
        expect(api.getFrom).toHaveBeenCalledWith('status');
    });
    it('hides the entry when applying is unavailable and no application exists', async () => {
        expect(await renderMenu({ can_apply: false, application: null })).not.toContain('href="/creator"');
    });
    it('keeps monetization controls off another user’s profile', async () => {
        expect(await renderMenu({ can_apply: true, application: null }, false)).not.toContain('href="/creator"');
        expect(api.getFrom).not.toHaveBeenCalled();
    });
});
