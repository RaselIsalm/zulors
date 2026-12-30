<template>
    <div class="face" :class="{ frozen: card?.status === 'inactive' }">
        <div class="flex items-center justify-between gap-2">
            <span class="text-xs tracking-[.2em]">VIRTUAL</span>
            <span class="inline-flex items-center gap-2 text-base font-semibold"><img :src="logo" alt="" class="size-6 object-contain">Zulors</span>
        </div>
        <div class="flex items-end justify-between gap-2">
            <div class="min-w-0 space-y-1">
                <div class="line-clamp-2 wrap-anywhere uppercase">{{ card?.name_on_card || (card ? '' : $t('virtual_cards.standard')) }}</div>
                <div v-if="card?.last_four" class="tracking-widest">•••• {{ card.last_four }}</div>
            </div>
            <span v-if="card?.brand" class="text-base font-bold italic uppercase">{{ card.brand }}</span>
        </div>
    </div>
</template>

<script setup>
defineProps({ card: Object });
const logo = embedder('assets.logos.url');
</script>

<style scoped>
.face {
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    width: min(100%, 24rem);
    margin-inline: auto;
    aspect-ratio: 1.586;
    padding: clamp(1rem, 4vw, 1.5rem);
    border-radius: 1rem;
    color: white;
    font-size: .875rem;
    background:
        radial-gradient(ellipse at 115% 120%, #8880ff80, transparent 52%),
        linear-gradient(120deg, transparent 32%, #ffffff0e 32.2%, transparent 70%),
        radial-gradient(ellipse at 8% 0%, #444556, transparent 65%), #161722;
    box-shadow: inset 0 0 0 1px #ffffff24, inset 0 1px #ffffff26, 0 12px 32px -16px #5144bd80;
}
.frozen { filter: grayscale(1); }
</style>
