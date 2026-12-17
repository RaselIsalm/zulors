<template>
    <div class="w-[96px] shrink-0 px-1 py-1 text-center">
        <div class="relative isolate mx-auto size-[80px]">
            <RouterLink
                v-bind:to="{ name: 'profile_index', params: { id: userData.username } }"
                v-bind:aria-label="userData.name || userData.username"
                class="block size-full rounded-full focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-900"
            >
                <StoryRailAvatar class="size-full" v-bind:src="userData.avatar_url" v-bind:ring="item.has_active_story ? 'unseen' : undefined" loading="lazy"></StoryRailAvatar>
            </RouterLink>

            <button
                class="absolute -bottom-1 -right-1 z-20 inline-flex size-7 items-center justify-center rounded-full border-2 border-bg-pr bg-lab-pr2 text-bg-pr transition-transform hover:scale-110 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-900 disabled:cursor-wait disabled:opacity-70"
                type="button"
                v-bind:disabled="isLoading || relationship.following || relationship.requested"
                v-bind:aria-label="buttonLabel"
                v-on:click.stop="handleFollow"
            >
                <span v-if="isLoading" class="size-4 rounded-full border-2 border-current border-t-transparent animate-spin"></span>
                <SvgIcon
                    v-else
                    v-bind:name="relationship.following ? 'user-check-01' : 'user-plus-01'"
                    type="line"
                    classes="size-4"
                ></SvgIcon>
            </button>
        </div>
        <RouterLink
            v-bind:to="{ name: 'profile_index', params: { id: userData.username } }"
            class="mt-3 block truncate rounded-sm text-cap-s font-semibold text-lab-pr focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-900"
        >
            {{ userData.name || userData.username }}
        </RouterLink>
    </div>
</template>

<script>
    import { computed, defineComponent, ref } from 'vue';
    import { colibriFollow } from '@/kernel/services/follows/index.js';
    import { colibriSounds } from '@/kernel/services/sounds/index.js';
    import StoryRailAvatar from './StoryRailAvatar.vue';

    export default defineComponent({
        props: {
            item: {
                type: Object,
                required: true
            }
        },
        emits: ['followed'],
        components: { StoryRailAvatar },
        setup: function(props, context) {
            const isLoading = ref(false);
            const userData = computed(() => props.item.user || {});
            const relationship = ref({
                ...(userData.value.meta?.relationship?.follow || props.item.relationship || {})
            });

            const notify = (message, duration = 2600) => {
                if(typeof window.toastSuccess === 'function') {
                    window.toastSuccess(message, duration);
                }
            };

            return {
                userData: userData,
                relationship: relationship,
                isLoading: isLoading,
                buttonLabel: computed(() => {
                    if(relationship.value.following) {
                        return __t('labels.follow_accepted_button');
                    }

                    if(relationship.value.requested) {
                        return __t('labels.follow_requested_button');
                    }

                    return __t('labels.follow_button');
                }),
                handleFollow: async () => {
                    if(isLoading.value || relationship.value.following || relationship.value.requested) {
                        return;
                    }

                    isLoading.value = true;

                    try {
                        const response = await colibriFollow().user(userData.value.id).follow();
                        const follow = response?.relationship?.follow;

                        if(! follow) {
                            throw new Error(response?.message || 'Follow could not be completed.');
                        }

                        relationship.value = { ...relationship.value, ...follow };

                        if(follow.following) {
                            notify(`Following ${userData.value.name || userData.value.username}`);
                        }
                        else if(follow.requested) {
                            notify(`Follow request sent to ${userData.value.name || userData.value.username}`);
                        }

                        colibriSounds.uiFeedback();
                        context.emit('followed', {
                            userId: userData.value.id,
                            relationship: follow
                        });
                    }
                    catch(error) {
                        if(typeof window.toastError === 'function') {
                            window.toastError(error?.message || 'Follow could not be completed.');
                        }
                    }
                    finally {
                        isLoading.value = false;
                    }
                }
            };
        }
    });
</script>
