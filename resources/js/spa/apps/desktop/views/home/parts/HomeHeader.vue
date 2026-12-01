<template>
    <PageHeader v-if="userData" v-bind:titleText="$t('labels.hello_user', { name: userData.first_name })">
        <Popover v-slot="{ open, close }" class="relative">
            <PopoverButton
                class="flex size-11 items-center justify-center rounded-lg text-lab-sc transition-colors hover:bg-fill-fv focus-visible:outline-2 focus-visible:outline-brand-900"
                v-bind:class="{ 'bg-fill-fv': open }"
                v-bind:aria-label="$t('labels.nav_menu.home_options')">
                <SvgIcon
                    name="chevron-down"
                    classes="size-5 transition-transform duration-150 motion-reduce:transition-none"
                    v-bind:class="{ 'rotate-180': open }"
                    aria-hidden="true"></SvgIcon>
            </PopoverButton>

            <Transition
                enter-active-class="transition duration-150 ease-out motion-reduce:transition-none"
                enter-from-class="-translate-y-1 opacity-0 motion-reduce:translate-y-0"
                leave-active-class="transition duration-100 ease-in motion-reduce:transition-none"
                leave-to-class="-translate-y-1 opacity-0 motion-reduce:translate-y-0">
                <PopoverPanel
                    class="absolute right-0 top-full z-50 mt-1 w-80 max-w-[calc(100vw-2rem)] max-h-[min(22rem,60dvh)] overflow-y-auto rounded-2xl border border-bord-pr bg-bg-pr p-1.5 shadow-sm"
                    role="group"
                    v-bind:aria-label="$t('labels.nav_menu.home_options')">
                    <component
                        v-for="item in menuItems"
                        v-bind:key="item.key"
                        v-bind:is="item.to ? RouterLink : 'button'"
                        v-bind:to="item.to"
                        v-bind:type="item.to ? undefined : 'button'"
                        class="flex min-h-12 w-full items-center gap-3 rounded-lg px-2.5 py-2 text-left leading-snug text-lab-pr transition-colors hover:bg-fill-fv focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-brand-900"
                        v-on:click="selectItem(item, close)">
                        <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-fill-fv text-lab-pr2" aria-hidden="true">
                            <AvatarSmall v-if="item.avatar" v-bind:avatarSrc="item.avatar" v-bind:rounded="false" class="max-h-full max-w-full overflow-hidden rounded-lg"></AvatarSmall>
                            <SvgIcon v-else v-bind:name="item.icon" type="line" classes="size-5"></SvgIcon>
                        </span>
                        <span class="min-w-0 flex-1">
                            <span class="block break-words text-par-m font-normal">{{ item.displayName || $t(item.label) }}</span>
                            <span class="block text-par-s text-lab-sc">{{ $t(item.description) }}</span>
                        </span>
                        <SvgIcon name="chevron-right" classes="size-4 shrink-0 text-lab-sc" aria-hidden="true"></SvgIcon>
                    </component>
                </PopoverPanel>
            </Transition>
        </Popover>
    </PageHeader>
</template>

<script setup>
import { computed } from 'vue';
import { RouterLink } from 'vue-router';
import { Popover, PopoverButton, PopoverPanel } from '@headlessui/vue';
import { useAuthStore } from '@D/store/auth/auth.store.js';
import { colibriEventBus } from '@/kernel/events/bus/index.js';
import PageHeader from '@D/components/layout/PageHeader.vue';
import AvatarSmall from '@D/components/general/avatars/AvatarSmall.vue';

const authStore = useAuthStore();
const userData = computed(() => authStore.userData);
const shortcuts = [
    { key: 'theme', icon: 'moon-02', route: 'settings_theme' },
    { key: 'language', icon: 'translate-01', route: 'settings_language' },
    { key: 'bookmarks', icon: 'bookmark', route: 'bookmarks_index' },
];

const menuItems = computed(() => [
    {
        key: 'switch_account',
        icon: 'user-01',
        displayName: userData.value?.name,
        label: 'labels.nav_menu.switch_account.title',
        description: 'labels.nav_menu.switch_account.description',
        avatar: userData.value?.avatar_url,
    },
    ...shortcuts.map(({ key, icon, route }) => ({
        key,
        icon,
        label: `labels.nav_menu.${key}.title`,
        description: `labels.nav_menu.${key}.description`,
        to: { name: route },
    })),
]);

function selectItem(item, close) {
    close();
    if(!item.to) colibriEventBus.emit('account-switcher:open');
}
</script>
