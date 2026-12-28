<template>
    <div class="ad-reel-overlay pointer-events-none absolute inset-x-0 bottom-0 z-30 text-white">
        <div class="pointer-events-none absolute inset-0 bg-gradient-to-t from-black/95 via-black/50 to-transparent"></div>
        <div class="ad-reel-overlay-content relative min-w-0 space-y-2.5 px-4 pb-4 pt-12">
            <div v-if="adData.headline || adData.title || adData.cta_enabled" class="flex items-center gap-2">
                <p class="min-w-0 flex-1 break-words text-sm font-semibold">{{ adData.headline || adData.title }}</p>
                <AdPlacementCta v-if="adData.cta_enabled && (preview || adData.click_url)"
                    class="ad-reel-cta pointer-events-auto max-w-[60%] shrink-0 shadow-lg shadow-black/25"
                    :ad-data="adData" :preview="preview" :aria-busy="navigation?.openingMessage.value || undefined"
                    @activate="activate" />
            </div>
            <div class="flex min-w-0 items-center gap-2">
                <RouterLink v-if="!preview && advertiser.username" class="pointer-events-auto flex min-w-0 items-center gap-2" v-bind:to="{ name: 'profile_index', params: { id: advertiser.username } }" v-on:click.stop>
                    <img v-if="advertiser.avatar_url" class="size-8 shrink-0 rounded-full object-cover ring-1 ring-white/30" v-bind:src="advertiser.avatar_url" v-bind:alt="advertiser.name">
                    <span class="truncate text-sm font-semibold">{{ advertiser.name || advertiser.username }}</span>
                    <span v-if="advertiser.verified" aria-label="Verified" class="shrink-0 text-blue-400">●</span>
                </RouterLink>
                <div v-else class="flex min-w-0 items-center gap-2">
                    <img v-if="advertiser.avatar_url" class="size-8 shrink-0 rounded-full object-cover ring-1 ring-white/30" :src="advertiser.avatar_url" alt="">
                    <span class="truncate text-sm font-semibold">{{ advertiser.name }}</span>
                    <VerificationBadge v-if="advertiser.verified" size="xs" />
                </div>
                <button v-if="!preview && canFollow" type="button" class="pointer-events-auto shrink-0 rounded-lg border border-white/70 px-2.5 py-1 text-xs font-semibold text-white disabled:opacity-60" v-bind:disabled="followLoading" v-on:click.stop="toggleFollow">{{ followLabel }}</button>
            </div>
            <div v-if="caption" class="min-w-0 text-xs leading-5 text-white/90">
                <p v-bind:class="expanded ? 'max-h-28 overflow-y-auto' : 'line-clamp-2'">{{ caption }}</p>
                <button v-if="caption.length > 90" type="button" class="pointer-events-auto font-semibold text-white" :aria-expanded="expanded" v-on:click.stop="expanded = !expanded">{{ expanded ? 'See less' : 'See more' }}</button>
            </div>
            <div class="flex items-center gap-1 text-[11px] font-semibold text-white/75">
                <span>{{ labels.ad || 'Ad' }} · {{ labels.sponsored || 'Sponsored' }}</span>
                <AdDisclosureMenu v-if="!preview" class="pointer-events-auto" v-bind:adData="adData" placement="reels" v-on:hide="$emit('hide')"></AdDisclosureMenu>
            </div>
        </div>
    </div>
</template>

<script setup>
import { useAdMessageNavigation } from '@/kernel/services/ads/messenger.js';
import AdPlacementCta from './AdPlacementCta.vue';
import { computed, ref } from 'vue';
import { colibriFollow } from '@/kernel/services/follows/index.js';
import AdDisclosureMenu from './AdDisclosureMenu.vue';
import VerificationBadge from '@/kernel/vue/components/general/badges/VerificationBadge.vue';

const props = defineProps({ adData: { type: Object, required: true }, preview: Boolean, labels: { type: Object, default: () => ({}) } });
const emit = defineEmits(['hide', 'activate']);
const navigation = props.preview ? null : useAdMessageNavigation();

function activate(event) {
    if (props.preview) emit('activate', event);
    else navigation.openMessage(event, props.adData);
}
const advertiser = computed(() => props.preview && props.adData.source_type === 'post'
    ? (props.adData.post_author || props.adData.source_post?.relations?.user || props.adData.advertiser || {})
    : (props.adData.advertiser || {}));
const caption = computed(() => props.adData.primary_text || props.adData.content || props.adData.source_post?.content || props.adData.title || '');
const follow = ref({ ...advertiser.value.meta?.relationship?.follow });
const followLoading = ref(false);
const expanded = ref(false);
const canFollow = computed(() => !advertiser.value.is_auth_user && Boolean(follow.value.can_follow));
const followLabel = computed(() => follow.value.following ? 'Following' : (follow.value.requested ? 'Requested' : 'Follow'));

const toggleFollow = async () => {
    if(followLoading.value || !advertiser.value.id) return;
    followLoading.value = true;
    try {
        const result = await colibriFollow().user(advertiser.value.id).follow();
        if(result?.relationship?.follow) follow.value = { ...follow.value, ...result.relationship.follow };
    } finally {
        followLoading.value = false;
    }
};
</script>

<style scoped>
.ad-reel-overlay { right: 3.75rem; }
@media (max-height: 680px) {
    .ad-reel-overlay-content { row-gap: .25rem; }
    .ad-reel-overlay p { -webkit-line-clamp: 1; }
}
</style>
