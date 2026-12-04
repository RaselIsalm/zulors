<template>
    <div v-if="adData.cta_enabled && (preview || adData.click_url)" class="ad-feed-attachment flex min-h-16 items-center justify-between gap-3 border-y border-bord-pr bg-fill-fv px-4 py-2">
        <p class="min-w-0 flex-1 line-clamp-2 text-sm font-semibold leading-5 text-lab-pr2">{{ adData.headline || adData.title }}</p>
        <component :is="preview ? (adData.destination_type === 'zulors_message' ? 'button' : 'span') : 'a'" :type="preview && adData.destination_type === 'zulors_message' ? 'button' : undefined" :class="{ 'order-first': adData.destination_type === 'zulors_message' }" class="inline-flex min-h-11 shrink-0 items-center justify-center gap-2 rounded-xl bg-brand-900 px-4 text-sm font-medium text-white transition-opacity hover:opacity-90 active:opacity-75" v-bind:href="adData.click_url" :target="adData.destination_type === 'zulors_message' ? undefined : '_blank'" rel="noopener"
            :aria-busy="openingMessage || undefined" @click.stop="preview ? (adData.destination_type === 'zulors_message' && $emit('preview-message')) : openMessage($event, adData)" >
            <SvgIcon v-if="adData.cta_icon" v-bind:name="adData.cta_icon" v-bind:type="adData.cta_icon === 'whatsapp' ? 'social' : 'line'" classes="size-4"></SvgIcon>
            <span>{{ adData.cta_text }}</span>
        </component>
    </div>
</template>

<script setup>
import { useAdMessageNavigation } from '@/kernel/services/ads/messenger.js';
defineEmits(['preview-message']);
import SvgIcon from '@/kernel/vue/components/icons/SvgIcon.vue';
const props = defineProps({ adData: { type: Object, required: true }, preview: Boolean });
const { openMessage, openingMessage } = props.preview ? {} : useAdMessageNavigation();
</script>
