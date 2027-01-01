<template>
    <div class="card-stage" :class="{ portrait, issuing, flipped: !!details }">
        <div class="flipper">
        <div class="face" :class="{ frozen: card?.status === 'inactive' }">
            <div class="flex items-center justify-between gap-2">
                <span v-if="!portrait" class="text-xs tracking-[.2em]">VIRTUAL</span>
                <span class="wordmark inline-flex items-center gap-1 text-base font-semibold"><img :src="logo" alt="" class="size-6 object-contain">Zulors</span>
            </div>
            <span v-if="portrait" class="self-end text-xs tracking-[.2em]">VIRTUAL</span>
            <div v-else-if="card" class="flex items-end justify-between gap-2">
                <div class="min-w-0 space-y-1">
                    <div v-if="card.nickname" class="line-clamp-2 wrap-anywhere uppercase">{{ card.nickname }}</div>
                    <div v-if="card.last_four" class="tracking-widest">•••• {{ card.last_four }}</div>
                </div>
                <span v-if="card.brand" class="text-base font-bold italic uppercase">{{ card.brand }}</span>
            </div>
        </div>
        <div v-if="details" class="face back" :aria-label="$t('virtual_cards.card_details')">
            <span class="back-heading">{{ $t('virtual_cards.card_details') }}</span>
            <div class="back-fields">
                <div class="back-field">
                    <span class="back-label"><SvgIcon name="credit-card-02" type="line" classes="size-4" aria-hidden="true" />{{ $t('virtual_cards.card_number') }}</span>
                    <div class="back-value-row"><span class="back-number">{{ formattedNumber }}</span><button type="button" class="copy-button" :aria-label="$t('virtual_cards.copy_card_number')" @click="$emit('copy', 'number')"><SvgIcon name="copy-06" type="line" classes="size-5" aria-hidden="true" /></button></div>
                </div>
                <div class="back-bottom">
                    <div class="back-field">
                        <span class="back-label"><SvgIcon name="calendar-01" type="line" classes="size-4" aria-hidden="true" />{{ $t('virtual_cards.expiry_date') }}</span>
                        <div class="back-value-row"><span>{{ expiry }}</span><button type="button" class="copy-button" :aria-label="$t('virtual_cards.copy_expiry_date')" @click="$emit('copy', 'expiry')"><SvgIcon name="copy-06" type="line" classes="size-5" aria-hidden="true" /></button></div>
                    </div>
                    <div class="back-field">
                        <span class="back-label"><SvgIcon name="eye-off" type="line" classes="size-4" aria-hidden="true" />{{ $t('virtual_cards.security_code') }}</span>
                        <div class="back-value-row"><span>{{ details.cvv }}</span><button type="button" class="copy-button" :aria-label="$t('virtual_cards.copy_security_code')" @click="$emit('copy', 'cvv')"><SvgIcon name="copy-06" type="line" classes="size-5" aria-hidden="true" /></button></div>
                    </div>
                </div>
            </div>
        </div>
        </div>
        <div v-if="loading" class="loading-cover" role="status" :aria-label="$t('labels.loading')"><span class="loading-spinner" aria-hidden="true"></span></div>
    </div>
</template>

<script setup>
import { computed } from 'vue';
import SvgIcon from '@/kernel/vue/components/icons/SvgIcon.vue';

const props = defineProps({ card: Object, portrait: Boolean, issuing: Boolean, details: Object, loading: Boolean });
defineEmits(['copy']);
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
.flipper { position: absolute; inset: 0; transform-style: preserve-3d; transition: transform .55s cubic-bezier(.2,.8,.2,1); }
.flipped .flipper { transform: rotateY(180deg); }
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
}
.back { transform: translateY(-50%) rotateY(180deg); background: linear-gradient(145deg, var(--color-bg-pr), var(--color-fill-fv)); color: var(--color-lab-pr); box-shadow: inset 0 0 0 1px var(--color-bord-pr), 0 12px 32px -16px #0004; }
.back-heading { color: var(--color-lab-sc); font-size: .75rem; font-weight: 600; letter-spacing: .16em; text-transform: uppercase; }
.back-fields { display: grid; gap: clamp(.65rem, 2vw, 1rem); }
.back-field { min-width: 0; }
.back-label { display: flex; align-items: center; gap: .35rem; color: var(--color-lab-sc); font-size: .7rem; }
.back-value-row { display: flex; align-items: center; justify-content: space-between; gap: .25rem; margin-top: .2rem; font-size: clamp(.85rem, 3.3vw, 1.15rem); font-weight: 600; font-variant-numeric: tabular-nums; }
.back-number { white-space: nowrap; letter-spacing: .035em; }
.back-bottom { display: grid; grid-template-columns: 1fr 1fr; gap: .75rem; }
.copy-button { display: inline-flex; flex: none; align-items: center; justify-content: center; width: 2rem; height: 2rem; border-radius: .5rem; color: var(--color-lab-sc); }
.copy-button:hover, .copy-button:focus-visible { background: var(--color-fill-qt); color: var(--color-lab-pr); }
.copy-button:focus-visible { outline: 2px solid currentColor; outline-offset: 2px; }
.loading-cover { position: absolute; inset: 0; display: grid; place-items: center; border-radius: 1rem; background: #10121ab8; }
.loading-spinner { width: 2rem; height: 2rem; border: 3px solid #ffffff66; border-top-color: white; border-radius: 50%; animation: spin .7s linear infinite; }
@keyframes spin { to { transform: rotate(360deg); } }
.frozen { filter: grayscale(1); }
@media (prefers-reduced-motion: reduce) { .flipper { transition: none; } .loading-spinner { animation: none; } }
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
