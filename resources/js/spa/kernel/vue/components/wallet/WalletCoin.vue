<template>
    <span class="inline-flex min-w-0 items-center gap-2.5">
        <svg class="size-8 shrink-0" viewBox="0 0 32 32" aria-hidden="true">
            <g v-if="coin.code === 'usdtbsc'">
                <circle cx="16" cy="16" r="16" fill="#159878" />
                <path fill="white" d="M7 7h18v4h-7v15h-4V11H7z"/>
                <ellipse cx="16" cy="16" rx="11" ry="2.3" fill="none" stroke="white" stroke-width="1.4"/>
            </g>
            <g v-else-if="coin.code === 'bnbbsc'">
                <circle cx="16" cy="16" r="16" fill="#f3ba2f"/>
                <path fill="#191913" d="m16 4 7 7-2.7 2.7L16 9.4l-4.3 4.3L9 11zm0 24-7-7 2.7-2.7 4.3 4.3 4.3-4.3L23 21zM4 16l3-3 3 3-3 3zm9 0 3-3 3 3-3 3zm9 0 3-3 3 3-3 3z"/>
            </g>
        </svg>
        <span class="min-w-0 text-start leading-tight">
            <span class="block text-par-m font-medium text-lab-pr">{{ coin.ticker }}</span>
            <span class="block text-par-s text-lab-sc">{{ coin.network }}</span>
        </span>
    </span>
</template>

<script setup>
defineProps({ coin: { type: Object, required: true } });
</script>
