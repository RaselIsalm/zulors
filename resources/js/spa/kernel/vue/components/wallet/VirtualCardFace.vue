<template>
    <div class="card-stage" :class="{ portrait, issuing }">
        <div class="face" :class="{ frozen: card?.status === 'inactive' }">
            <div class="flex items-center justify-between gap-2">
                <span v-if="!portrait" class="text-xs tracking-[.2em]">VIRTUAL</span>
                <span class="wordmark inline-flex items-center gap-1 text-base font-semibold"><img :src="logo" alt="" class="size-6 object-contain">Zulors</span>
            </div>
            <span v-if="portrait" class="self-end text-xs tracking-[.2em]">VIRTUAL</span>
            <div v-else-if="card" class="flex items-end justify-between gap-2">
                <div class="min-w-0 space-y-1">
                    <div v-if="card.name_on_card" class="line-clamp-2 wrap-anywhere uppercase">{{ card.name_on_card }}</div>
                    <div v-if="card.last_four" class="tracking-widest">•••• {{ card.last_four }}</div>
                </div>
                <span v-if="card.brand" class="text-base font-bold italic uppercase">{{ card.brand }}</span>
            </div>
        </div>
    </div>
</template>

<script setup>
defineProps({ card: Object, portrait: Boolean, issuing: Boolean });
const logo = embedder('assets.logos.url');
</script>

<style scoped>
.card-stage {
    position: relative;
    width: min(100%, 24rem);
    margin-inline: auto;
    aspect-ratio: 1.586;
}
.portrait {
    width: min(100%, clamp(14rem, 41vh, 24rem));
    width: min(100%, clamp(14rem, 41svh, 24rem));
    aspect-ratio: 1;
}
.portrait .face { transform: translateY(-50%) rotate(90deg); }
.portrait .wordmark { font-size: 1.25rem; }
.portrait .wordmark img { width: 1.875rem; height: 1.875rem; }
.face {
    position: absolute;
    top: 50%;
    transform: translateY(-50%);
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    width: 100%;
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
@media (prefers-reduced-motion: no-preference) {
    .issuing { animation: settle .55s ease-out; }
    .issuing .face { animation: turn .55s ease-out; }
}
@keyframes settle {
    from { aspect-ratio: 1; }
    to { aspect-ratio: 1.586; }
}
@keyframes turn {
    from { transform: translateY(-50%) rotate(90deg); }
    50% { transform: translateY(-50%) rotate(45deg) scale(.78); }
    to { transform: translateY(-50%) rotate(0deg); }
}
</style>
