<template>
    <article class="w-full max-w-sm overflow-hidden rounded-xl border border-bord-pr bg-fill-pr text-lab-pr">
        <div v-if="card.reference_only" class="px-3 py-2 text-xs text-lab-sc">
            {{ $t('chat.ad_messenger.attribution') }} · {{ card.title }}
        </div>
        <template v-else>
            <div v-if="card.greeting" class="whitespace-pre-wrap break-words border-b border-bord-pr px-3 py-2 text-sm">
                <span class="mb-1 block text-xs font-semibold text-lab-sc">{{ $t('chat.ad_messenger.greeting') }}</span>
                {{ card.greeting }}
            </div>
            <div class="flex min-w-0 items-start gap-3 p-3">
                <img v-if="card.thumbnail_url" :src="card.thumbnail_url" alt="" class="size-14 shrink-0 rounded-lg object-cover" loading="lazy">
                <div class="min-w-0 break-words">
                    <p class="text-xs font-medium text-lab-sc">{{ $t('chat.ad_messenger.attribution') }}</p>
                    <p class="text-sm font-semibold">{{ card.title }}</p>
                    <p v-if="card.description" class="mt-1 line-clamp-3 text-xs text-lab-sc">{{ card.description }}</p>
                    <a v-if="card.view_url" :href="card.view_url" target="_blank" rel="noopener" class="mt-1 inline-flex min-h-8 items-center text-xs font-semibold underline">
                        {{ $t(card.source === 'post' ? 'chat.ad_messenger.view_post' : 'chat.ad_messenger.view_ad') }}
                    </a>
                    <p v-else class="mt-1 text-xs text-lab-sc">
                        {{ $t(preview ? (card.source === 'post' ? 'chat.ad_messenger.view_post' : 'chat.ad_messenger.view_ad') : 'chat.ad_messenger.unavailable') }}
                    </p>
                </div>
            </div>
        </template>
    </article>
</template>

<script setup>
defineProps({ card: { type: Object, required: true }, preview: Boolean });
</script>
