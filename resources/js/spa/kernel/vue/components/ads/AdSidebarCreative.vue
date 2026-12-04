<template>
    <div :class="mobile ? '' : 'overflow-hidden rounded-2xl border border-bord-pr shadow-xs transition-shadow hover:shadow-md'">
        <div class="relative overflow-hidden">
            <slot name="media" />
            <span class="absolute top-3 left-3 rounded-full py-1.5 text-cap-s leading-none text-white backdrop-blur-xs"
                :class="mobile ? 'bg-black/20 px-2' : 'bg-black/30 px-2.5 font-semibold'">
                {{ adLabel }} · Sponsored
            </span>
        </div>
        <div class="p-4">
            <h4 class="mb-1 text-par-l font-semibold text-lab-pr">{{ title }}</h4>
            <p class="mb-2 text-par-s text-lab-sc">{{ caption }}</p>
            <slot />
        </div>
    </div>
</template>

<script setup>
defineProps({ mobile: Boolean, title: String, caption: String, adLabel: String });
</script>
