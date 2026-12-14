<template>
    <main class="fixed inset-0 z-[100] flex flex-col items-center justify-center gap-4 bg-bg-pr px-6 text-center text-lab-pr">
        <img class="w-24" v-bind:src="$embedder('assets.logos.url')" alt="Zulors">
        <p v-if="status === 'failed'" role="alert">{{ $t('prompt.logout.failed') }}</p>
        <p v-else role="status">{{ $t('prompt.logout.submitting') }}</p>
        <button v-if="status === 'failed'" type="button" class="rounded-full bg-lab-pr px-5 py-2 font-semibold text-bg-pr" v-on:click="$emit('retry')">
            {{ $t('prompt.logout.retry') }}
        </button>
    </main>
</template>

<script setup>
    defineProps({ status: { type: String, required: true } });
    defineEmits(['retry']);
</script>
