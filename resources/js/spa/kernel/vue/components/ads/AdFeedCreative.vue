<template>
    <article class="border-b border-bord-tr bg-bg-pr text-lab-pr2">
        <div class="flex items-center gap-3 px-4 pt-4">
            <RouterLink v-if="!preview && advertiser.username" v-bind:to="{ name: 'profile_index', params: { id: advertiser.username } }" class="flex min-w-0 flex-1 items-center gap-3">
                <img class="size-10 shrink-0 rounded-full object-cover" v-bind:src="author.avatar_url" alt="">
                <span class="min-w-0">
                    <strong class="flex items-center gap-1 truncate text-sm">
                        <span class="truncate">{{ author.name }}</span>
                        <VerificationBadge v-if="author.verified" size="xs" />
                    </strong>
                    <small class="text-lab-sc">{{ labels.ad || 'Ad' }} · {{ labels.sponsored || 'Sponsored' }}</small>
                </span>
            </RouterLink>
            <div v-else class="flex min-w-0 flex-1 items-center gap-3">
                <img class="size-10 shrink-0 rounded-full object-cover" v-bind:src="author.avatar_url" alt="">
                <span class="min-w-0">
                    <strong class="flex items-center gap-1 truncate text-sm">
                        <span class="truncate">{{ author.name }}</span>
                        <VerificationBadge v-if="author.verified" size="xs" />
                    </strong>
                    <small class="text-lab-sc">{{ labels.ad || 'Ad' }} · {{ labels.sponsored || 'Sponsored' }}</small>
                </span>
            </div>
            <AdDisclosureMenu v-if="!preview" v-bind:adData="adData" placement="feed" v-on:hide="$emit('hide')"></AdDisclosureMenu>
        </div>
        <div v-if="caption" class="px-4 py-3 text-sm leading-6">
            <p v-bind:class="expanded ? 'whitespace-pre-line' : 'line-clamp-3 whitespace-pre-line'">{{ caption }}</p>
            <button v-if="caption.length > 150" type="button" class="font-semibold text-lab-sc" :aria-expanded="expanded" v-on:click="expanded = !expanded">{{ expanded ? (labels.see_less || 'See less') : (labels.see_more || 'See more') }}</button>
        </div>
        <slot name="media">
            <AdFeedMedia :ad-data="adData" :preview="preview" />
        </slot>
        <p v-if="adData.product?.price" class="px-4 py-2 text-sm font-semibold">{{ adData.product.price }}</p>
        <AdFeedAttachment v-bind:adData="adData" :preview="preview" @activate="$emit('activate', $event)" />
    </article>
</template>

<script setup>
import { computed, ref } from 'vue';
import AdDisclosureMenu from './AdDisclosureMenu.vue';
import AdFeedMedia from './AdFeedMedia.vue';
import AdFeedAttachment from './AdFeedAttachment.vue';
import VerificationBadge from '@/kernel/vue/components/general/badges/VerificationBadge.vue';

const props = defineProps({
    adData: { type: Object, required: true },
    preview: Boolean,
    labels: { type: Object, default: () => ({}) },
});
defineEmits(['hide', 'activate']);
const advertiser = computed(() => props.adData.advertiser || {});
const author = computed(() => props.preview && props.adData.source_type === 'post'
    ? (props.adData.post_author || props.adData.source_post?.relations?.user || advertiser.value)
    : advertiser.value);
const caption = computed(() => props.adData.primary_text || props.adData.content || '');
const expanded = ref(false);
</script>
