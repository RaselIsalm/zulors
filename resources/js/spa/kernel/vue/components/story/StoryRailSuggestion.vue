<template>
    <div class="w-[88px] shrink-0 text-center">
        <RouterLink
            v-bind:to="{ name: 'profile_index', params: { id: userData.username } }"
            class="group block rounded-2xl px-1 py-1 transition-colors hover:bg-fill-qt focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-900"
        >
            <div class="relative mx-auto size-[68px] rounded-full bg-gradient-to-br from-brand-900 via-fuchsia-500 to-amber-400 p-[2px] shadow-sm transition-transform group-hover:scale-105">
                <div class="size-full overflow-hidden rounded-full border-2 border-bg-pr bg-fill-pr">
                    <img
                        class="size-full object-cover"
                        v-bind:src="userData.avatar_url || $embedder('config.user.default_avatar')"
                        v-on:error="replaceWithDefaultAvatar"
                        v-bind:alt="userData.name || ''"
                        loading="lazy"
                        decoding="async"
                    >
                </div>
                <span class="absolute -bottom-1 -right-1 inline-flex size-6 items-center justify-center rounded-full border-2 border-bg-pr bg-lab-pr2 text-bg-pr shadow-md">
                    <SvgIcon name="user-plus-01" type="line" classes="size-3.5"></SvgIcon>
                </span>
            </div>
            <span class="mt-1 block truncate text-cap-s font-semibold text-lab-pr">
                {{ userData.name || userData.username }}
            </span>
        </RouterLink>

        <button
            class="mt-1 inline-flex max-w-full items-center gap-1 rounded-full border border-fill-fv bg-fill-qt px-2 py-1 text-[10px] font-semibold text-lab-pr transition-colors hover:bg-fill-fv focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-900 disabled:cursor-wait disabled:opacity-60"
            type="button"
            v-bind:disabled="isLoading"
            v-bind:aria-label="buttonLabel"
            v-on:click="handleFollow"
        >
            <SvgIcon
                v-if="! isLoading"
                v-bind:name="relationship.following ? 'user-check-01' : 'user-plus-01'"
                type="line"
                classes="size-3"
            ></SvgIcon>
            <span v-else class="size-3 rounded-full border border-current border-t-transparent animate-spin"></span>
            <span class="truncate">{{ buttonLabel }}</span>
        </button>
    </div>
</template>

<script>
    import { computed, defineComponent, ref } from 'vue';
    import { colibriFollow } from '@/kernel/services/follows/index.js';
    import { colibriSounds } from '@/kernel/services/sounds/index.js';

    export default defineComponent({
        props: {
            item: {
                type: Object,
                required: true
            }
        },
        emits: ['followed'],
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
                },
                replaceWithDefaultAvatar: (event) => {
                    const image = event?.target;
                    const defaultAvatar = embedder('config.user.default_avatar');

                    if(image && defaultAvatar && image.src !== new URL(defaultAvatar, window.location.href).href) {
                        image.src = defaultAvatar;
                    }
                }
            };
        }
    });
</script>
