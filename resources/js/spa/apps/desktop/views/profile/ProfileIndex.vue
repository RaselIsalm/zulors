<template>
    <SidedContentLayout>
        <template v-slot:content>
            <TimelineContainer>
                <div class="block">
                    <div v-if="state.isLoading" class="block">
                        <HeaderSkeleton></HeaderSkeleton>
                    </div>
                    <div v-else class="block">
                        <div class="block">
                            <ProfileCover></ProfileCover>
                        </div>
                        <div class="p-4 pb-2">
                            <div class="flex justify-between items-start mb-2">
                                <div class="-mt-[78px]">
                                    <ProfileAvatar></ProfileAvatar>
                                </div>
                                <div class="shrink-0">
                                    <ProfileControls></ProfileControls>
                                </div>
                            </div>
                            <ProfileName></ProfileName>
                            <div class="my-3 empty:hidden">
                                <ProfileOverview></ProfileOverview>
                            </div>
                            <div class="block">
                                <ProfileMetrics></ProfileMetrics>
                            </div>
                        </div>
                    </div>
                </div>
                <div v-if="! state.isLoading" class="block">
                    <ContentTabs>
                        <TabsLink v-bind:link="{ name: 'profile_posts' }">
                            {{ $t('labels.posts') }}
                        </TabsLink>
                        <TabsLink v-bind:link="{ name: 'profile_media' }">
                            {{ $t('labels.media') }}
                        </TabsLink>
                        <TabsLink v-bind:link="{ name: 'profile_info' }">
                            {{ $t('labels.info') }}
                        </TabsLink>
                    </ContentTabs>
                </div>
                <div class="block border-t border-t-bord-pr">
                    <RouterView v-if="! state.isLoading || isTimelineRoute"></RouterView>
                    <template v-else>
                        <TimelinePublicationSkeleton v-for="i in 3" v-bind:key="i"></TimelinePublicationSkeleton>
                    </template>
                </div>

                <div v-if="! state.isLoading">
                    <div class="px-4 py-4 border-t border-t-bord-pr leading-zero">
                        <span class="text-cap-s text-lab-sc font-medium">{{ profileData.name }} @{{ profileData.username }}</span>
                    </div>
                </div>
            </TimelineContainer>
        </template>

        <template v-slot:sidebar>
            <FollowRecommendationList></FollowRecommendationList>
            <AdGridItem></AdGridItem>
        </template>
    </SidedContentLayout>

    <ScrollTopButton></ScrollTopButton>
</template>

<script>
    import { defineComponent, ref, reactive, provide, onMounted, watch, computed} from 'vue';
    import { useRoute, useRouter } from 'vue-router';
    import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
    import { useInstantRevalidation } from '@/kernel/vue/composables/instant-revalidation/index.js';
    import { normalizeProfileUsername, isValidProfileUsername } from '@/kernel/support/profile-routing/index.js';
    import { useAuthStore } from '@D/store/auth/auth.store.js';
    import { readLocalFirstSnapshot, writeLocalFirstSnapshot } from '@/kernel/services/cache/index.js';
    import { profileHeaderCacheKey, profileHeaderSnapshot, shouldHydrateCachedProfileSnapshot } from '@/kernel/services/cache/profile-cache.js';

    import ContentTabs from '@D/components/general/tabs/content/ContentTabs.vue';
    import TabsLink from '@D/components/general/tabs/content/parts/TabsLink.vue';
    import TimelineContainer from '@D/components/layout/TimelineContainer.vue';

    import TimelinePublicationSkeleton from '@D/components/timeline/feed/TimelinePublicationSkeleton.vue';
    import HeaderSkeleton from '@D/views/profile/parts/skeletons/HeaderSkeleton.vue';
    import ProfileAvatar from '@D/views/profile/parts/ProfileAvatar.vue';
    import ProfileControls from '@D/views/profile/parts/controls/ProfileControls.vue';
    import ProfileName from '@D/views/profile/parts/ProfileName.vue';
    import ProfileCover from '@D/views/profile/parts/ProfileCover.vue';
    import ProfileMetrics from '@D/views/profile/parts/ProfileMetrics.vue';
    import ProfileOverview from '@D/views/profile/parts/ProfileOverview.vue';
    import ScrollTopButton from '@D/components/inter-ui/buttons/ScrollTopButton.vue';
    import SidedContentLayout from '@D/components/layout/SidedContentLayout.vue';
    import FollowRecommendationList from '@D/components/recommend/follow/list/FollowRecommendationList.vue';
    import AdGridItem from '@D/components/ads/AdGridItem.vue';

    export default defineComponent({
        props: ['id'],
        setup: function(props) {
			const profileId = ref(normalizeProfileUsername(props.id));
            const route = useRoute();
            const router = useRouter();
            const authStore = useAuthStore();
            const isTimelineRoute = computed(() => ['profile_posts', 'profile_media'].includes(route.name));
            let profileRequestId = 0;
            const state = reactive({
                isLoading: true
            });

			watch(() => { return route.params.id; }, () => {
                const nextProfileId = normalizeProfileUsername(route.params.id);

				if(nextProfileId !== profileId.value) {
					profileId.value = nextProfileId;
					fetchProfile();
				}
			});

            const profileData = ref({});

            provide('profileData', profileData);

            onMounted(() => {
				profileId.value = normalizeProfileUsername(props.id);

                fetchProfile();
            });

            const redirectProfileHome = async () => {
                await router.replace({
                    name: 'home_index'
                }).catch(() => {});
            };

			const fetchProfile = async (showLoader = true) => {
				const requestId = ++profileRequestId;

                const currentProfileId = normalizeProfileUsername(profileId.value);
                profileId.value = currentProfileId;

                if(! isValidProfileUsername(currentProfileId)) {
                    if(showLoader) {
                        await redirectProfileHome();
                    }

                    return;
                }

                const cacheKey = profileHeaderCacheKey(authStore.user?.id, currentProfileId);
                const cachedProfile = cacheKey
                    ? readLocalFirstSnapshot(cacheKey, null, 30000, 5 * 60 * 1000).data
                    : null;

                if(cachedProfile && shouldHydrateCachedProfileSnapshot(profileData.value, showLoader)) {
                    profileData.value = cachedProfile;
                    state.isLoading = false;
                }
                else if(showLoader) {
                    profileData.value = {};
                    state.isLoading = true;
                }

                try {
				    const response = await colibriAPI().userProfile().params({ id: currentProfileId }).getFrom('profile');

                    if(requestId !== profileRequestId || currentProfileId !== profileId.value) {
                        return;
                    }

                    profileData.value = response.data.data;
                    if(cacheKey) {
                        writeLocalFirstSnapshot(cacheKey, profileHeaderSnapshot(response.data.data));
                    }
                } catch (error) {
                    if(requestId === profileRequestId && showLoader && ! cachedProfile) {
                        await redirectProfileHome();
                    }
                } finally {
                    if(requestId === profileRequestId) {
                        state.isLoading = false;
                    }
                }
			};

            useInstantRevalidation(async () => {
                await fetchProfile(false);
            }, {
                minDelay: 3000
            });

            return {
                state: state,
                profileData: profileData,
                isTimelineRoute: isTimelineRoute
            };
        },
        components: {
            ContentTabs: ContentTabs,
            TabsLink: TabsLink,
            TimelineContainer: TimelineContainer,
            HeaderSkeleton: HeaderSkeleton,
            ProfileAvatar: ProfileAvatar,
            ProfileControls: ProfileControls,
            ProfileName: ProfileName,
            ProfileCover: ProfileCover,
            ProfileMetrics: ProfileMetrics,
            ProfileOverview: ProfileOverview,
            TimelinePublicationSkeleton: TimelinePublicationSkeleton,
            ScrollTopButton: ScrollTopButton,
            SidedContentLayout: SidedContentLayout,
            FollowRecommendationList: FollowRecommendationList,
            AdGridItem: AdGridItem
        }
    });
</script>
