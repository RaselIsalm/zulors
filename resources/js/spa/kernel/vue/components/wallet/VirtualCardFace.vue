<template>
    <div class="card-stage" :class="{ portrait, issuing, flipped }">
        <div class="flipper">
        <div class="face" :class="{ frozen: locked }" :aria-hidden="flipped" :inert="flipped">
            <div class="flex items-center justify-between gap-2">
                <span v-if="!portrait || !card" class="text-xs tracking-[.2em]">VIRTUAL</span>
                <span class="wordmark inline-flex items-center gap-1 text-base font-semibold"><img :src="logo" alt="" class="size-6 object-contain">Zulors</span>
            </div>
            <span v-if="portrait && card" class="self-end text-xs tracking-[.2em]">VIRTUAL</span>
            <div v-else class="flex items-end justify-between gap-2">
                <div class="min-w-0 space-y-1">
                    <div v-if="card?.nickname || previewName" class="line-clamp-2 wrap-anywhere uppercase">{{ card?.nickname || previewName }}</div>
                    <div v-if="card?.last_four" class="tracking-widest">•••• {{ card?.last_four }}</div>
                </div>
                <span v-if="card?.brand" class="text-base font-bold italic uppercase">{{ card?.brand }}</span>
            </div>
        </div>
        <div v-if="locked" class="card-lock" role="img" :aria-label="$t('virtual_cards.status_' + card.status)">
            <SvgIcon name="lock-03" type="line" classes="size-12" aria-hidden="true" />
        </div>
        <div v-if="card && !portrait" class="face back" :aria-hidden="!flipped" :inert="!flipped" :aria-label="$t('virtual_cards.card_details')">
            <span class="back-heading">{{ $t('virtual_cards.card_details') }}</span>
            <div class="back-fields">
                <div class="back-field">
                    <span class="back-label"><SvgIcon name="credit-card-02" type="line" classes="size-4" aria-hidden="true" />{{ $t('virtual_cards.card_number') }}</span>
                    <div class="back-value-row"><span class="back-number">{{ details ? formattedNumber : '•••• •••• •••• ••••' }}</span><button v-if="details" type="button" class="copy-button" :aria-label="$t('virtual_cards.copy_card_number')" @click="$emit('copy', 'number')"><SvgIcon name="copy-06" type="line" classes="size-5" aria-hidden="true" /></button></div>
                </div>
                <div class="back-bottom">
                    <div class="back-field">
                        <span class="back-label"><SvgIcon name="calendar-01" type="line" classes="size-4" aria-hidden="true" />{{ $t('virtual_cards.expiry_date') }}</span>
                        <div class="back-value-row"><span>{{ details ? expiry : '•• / ••••' }}</span><button v-if="details" type="button" class="copy-button" :aria-label="$t('virtual_cards.copy_expiry_date')" @click="$emit('copy', 'expiry')"><SvgIcon name="copy-06" type="line" classes="size-5" aria-hidden="true" /></button></div>
                    </div>
                    <div class="back-field">
                        <span class="back-label"><SvgIcon name="eye-off" type="line" classes="size-4" aria-hidden="true" />{{ $t('virtual_cards.security_code') }}</span>
                        <div class="back-value-row"><span>{{ details?.cvv || '•••' }}</span><button v-if="details" type="button" class="copy-button" :aria-label="$t('virtual_cards.copy_security_code')" @click="$emit('copy', 'cvv')"><SvgIcon name="copy-06" type="line" classes="size-5" aria-hidden="true" /></button></div>
                    </div>
                </div>
            </div>
        </div>
        </div>
    </div>
</template>

<script setup>
import { computed } from 'vue';
import SvgIcon from '@/kernel/vue/components/icons/SvgIcon.vue';

const props = defineProps({ card: Object, previewName: String, portrait: Boolean, issuing: Boolean, details: Object, flipped: Boolean });
defineEmits(['copy']);
const locked = computed(() => ['inactive', 'closed', 'blocked', 'lost', 'stolen', 'expired'].includes(props.card?.status));
const formattedNumber = computed(() => String(props.details?.number || '').replace(/(.{4})/g, '$1 ').trim());
const expiry = computed(() => props.details ? String(props.details.expiry_month).padStart(2, '0') + ' / ' + props.details.expiry_year : '');
const logo = embedder('assets.logos.url');
</script>

<style scoped>
.card-stage {
    position: relative;
    width: min(100%, 24rem);
    margin-inline: auto;
    aspect-ratio: 1.586;
    perspective: 1000px;
}
.flipper { position: absolute; inset: 0; transform-style: preserve-3d; transform: translateZ(0) rotateY(0deg); will-change: transform; transition: transform .5s cubic-bezier(.4,0,.2,1); }
.flipped .flipper { transform: translateZ(0) rotateY(180deg); }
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
    backface-visibility: hidden;
    -webkit-backface-visibility: hidden;
}
.back { transform: translateY(-50%) rotateY(180deg); }
.back-heading { color: white; font-size: .875rem; font-weight: 400; letter-spacing: normal; }
.back-fields { display: grid; gap: clamp(.65rem, 2vw, 1rem); }
.back-field { min-width: 0; }
.back-label { display: flex; align-items: center; gap: .35rem; color: #ffffffb8; font-size: .7rem; }
.back-value-row { display: flex; align-items: center; justify-content: space-between; gap: .25rem; margin-top: .2rem; font-size: clamp(.85rem, 3.3vw, 1.15rem); font-weight: 600; font-variant-numeric: tabular-nums; }
.back-number { white-space: nowrap; letter-spacing: .035em; }
.back-bottom { display: grid; grid-template-columns: 1fr 1fr; gap: .75rem; }
.copy-button { display: inline-flex; flex: none; align-items: center; justify-content: center; width: 2rem; height: 2rem; border-radius: .5rem; color: #ffffffb8; }
.copy-button:hover, .copy-button:focus-visible { background: #ffffff24; color: white; }
.copy-button:focus-visible { outline: 2px solid currentColor; outline-offset: 2px; }
.face { transition: filter .25s ease; }
.frozen { filter: grayscale(1) blur(3px); }
.card-lock {
    position: absolute;
    inset: 0;
    display: grid;
    place-items: center;
    border-radius: 1rem;
    background: rgb(255 255 255 / 55%);
    color: #353535;
    backface-visibility: hidden;
    pointer-events: none;
}
@media (prefers-reduced-motion: reduce) {
    .face { transition: none; }
}
@media (prefers-reduced-motion: reduce) { .flipper { transition: none; } }
@media (prefers-reduced-motion: no-preference) {
    .issuing { animation: settle .55s ease-out; }
    .issuing .face:not(.back) { animation: turn .55s ease-out; }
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
