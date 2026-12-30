<template>
    <Dialog :open="true" class="relative z-[120] font-sans" @close="$emit('close')">
        <div class="fixed inset-0 bg-black/50" aria-hidden="true"></div>
        <div class="checkout-viewport fixed inset-0 flex items-center justify-center p-3">
            <DialogPanel class="flex max-h-full w-full min-w-0 flex-col overflow-hidden rounded-2xl border border-bord-pr bg-bg-pr text-lab-pr shadow-lg"
                :class="hosted ? 'h-full max-w-3xl' : 'max-w-[420px]'">
                <header class="flex shrink-0 items-center justify-between gap-2 border-b border-bord-pr py-2 ps-4 pe-2">
                    <DialogTitle class="min-w-0 text-par-l font-medium">
                        <WalletCoin v-if="quote && !hosted" :coin="quote" />
                        <span v-else class="sr-only">{{ $t('wallet.crypto') }}</span>
                    </DialogTitle>
                    <button type="button" :aria-label="$t('labels.close')" @click="$emit('close')"
                        class="inline-flex size-11 shrink-0 items-center justify-center rounded-full bg-fill-fv hover:bg-fill-qt focus-visible:outline-2 focus-visible:outline-brand-900">
                        <SvgIcon name="x" type="solid" classes="size-6" aria-hidden="true" />
                    </button>
                </header>
                <div v-if="checkout.processing" role="status" class="p-6 text-center text-par-m">
                    <span class="mx-auto mb-4 block size-7 animate-spin rounded-full border-2 border-bord-pr border-t-current motion-reduce:animate-none" aria-hidden="true"></span>
                    {{ $t('wallet.crypto_verifying') }}
                </div>
                <iframe v-else-if="hosted" class="min-h-0 w-full flex-1 bg-white" :src="checkout.url" :title="$t('wallet.crypto')"
                    sandbox="allow-scripts allow-same-origin allow-forms allow-popups allow-popups-to-escape-sandbox allow-top-navigation-by-user-activation"
                    allow="clipboard-write" referrerpolicy="no-referrer" @load="checkoutLoaded" />
                <div v-else class="min-h-0 overflow-y-auto overscroll-contain p-4 text-par-s text-lab-sc sm:p-5">
                    <dl v-if="quote.deposit_usd != null" class="mb-3 rounded-xl border border-bord-pr bg-fill-fv px-3 tabular-nums">
                        <div class="flex flex-wrap items-center justify-between gap-x-2 border-b border-bord-pr py-2 text-lab-pr">
                            <dt class="flex items-center gap-2 font-medium">
                                <SvgIcon name="wallet-02" type="line" classes="size-5 shrink-0" aria-hidden="true" />
                                {{ $t('wallet.wallet_credit') }}
                            </dt>
                            <dd class="wrap-anywhere text-xl font-semibold" dir="ltr">USD {{ quote.deposit_usd }}</dd>
                        </div>
                        <div class="flex flex-wrap justify-between gap-x-2 pt-2">
                            <dt>{{ $t('wallet.gateway_charge') }}</dt>
                            <dd dir="ltr">USD {{ quote.charge_usd }}</dd>
                        </div>
                        <div class="flex flex-wrap justify-between gap-x-2 pb-2 pt-1 font-medium text-lab-pr">
                            <dt>{{ $t('wallet.crypto_total') }}</dt>
                            <dd dir="ltr">USD {{ quote.total_usd }}</dd>
                        </div>
                    </dl>
                    <div class="flex items-center justify-between gap-2">
                        <span class="flex items-center gap-2">
                            <span class="size-2 shrink-0 rounded-full bg-amber-500" aria-hidden="true"></span>
                            {{ $t('wallet.crypto_waiting') }}
                        </span>
                        <span class="rounded-full bg-fill-qt px-2.5 py-1 font-medium tabular-nums text-lab-pr" dir="ltr" role="timer">{{ timer }}</span>
                    </div>
                    <figure class="my-3 text-center">
                        <canvas ref="qr" class="mx-auto h-auto w-[208px] max-w-full rounded-xl bg-white ring-1 ring-bord-pr" role="img" :aria-label="$t('wallet.crypto_qr')"></canvas>
                        <figcaption class="mt-2">{{ $t('wallet.crypto_qr') }}</figcaption>
                    </figure>
                    <dl class="divide-y divide-bord-pr rounded-xl border border-bord-pr bg-fill-fv px-3">
                        <div class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-2 py-2">
                            <dt>{{ $t('wallet.crypto_expected') }}</dt>
                            <dd class="col-start-1 select-all wrap-anywhere text-xl font-semibold tabular-nums text-lab-pr" dir="ltr">{{ quote.amount }} {{ quote.ticker }}</dd>
                            <dd class="col-start-2 row-span-2 row-start-1">
                                <WalletCopy :value="quote.amount" :label="$t('wallet.crypto_copy_amount')" />
                            </dd>
                        </div>
                        <div class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-2 py-2">
                            <dt>{{ $t('wallet.crypto_address') }}</dt>
                            <dd class="col-start-1 select-all break-all font-mono text-sm leading-5 text-lab-pr" dir="ltr">{{ quote.address }}</dd>
                            <dd class="col-start-2 row-span-2 row-start-1">
                                <WalletCopy :value="quote.address" :label="$t('wallet.copy_wallet_address')" />
                            </dd>
                        </div>
                    </dl>
                    <p class="mt-3 flex gap-2 leading-relaxed">
                        <SvgIcon name="info-circle" type="line" classes="size-5 shrink-0" aria-hidden="true" />
                        {{ $t('wallet.crypto_send', { coin: quote.ticker, network: quote.network }) }}
                    </p>
                    <div class="mt-3 flex flex-wrap justify-between gap-1 border-t border-bord-pr pt-3">
                        <span>{{ $t('wallet.provider_id') }}</span>
                        <span class="wrap-anywhere tabular-nums text-lab-pr" dir="ltr">{{ quote.payment_id }}</span>
                    </div>
                </div>
            </DialogPanel>
        </div>
    </Dialog>
</template>

<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { Dialog, DialogPanel, DialogTitle } from '@headlessui/vue';
import QRCode from 'qrcode';
import SvgIcon from '@/kernel/vue/components/icons/SvgIcon.vue';
import WalletCoin from './WalletCoin.vue';
import WalletCopy from './WalletCopy.vue';

const props = defineProps({ checkout: { type: Object, required: true } });
const emit = defineEmits(['close']);
const qr = ref(null);
const qrFailed = ref(false);
const now = ref(Date.now());
const quote = computed(() => props.checkout.quote);
const remaining = computed(() => Math.floor((props.checkout.deadline - now.value) / 1000));
const hosted = computed(() => !props.checkout.processing && (!quote.value || !(remaining.value > 0) || qrFailed.value));
const timer = computed(() => [Math.floor(remaining.value / 60), remaining.value % 60].map(n => String(n).padStart(2, '0')).join(':'));

watch(qr, async canvas => {
    if (!canvas || !quote.value) return;
    try {
        await QRCode.toCanvas(canvas, quote.value.address, { width: 416, margin: 4, errorCorrectionLevel: 'M' });
        canvas.style.removeProperty('width');
        canvas.style.removeProperty('height');
    } catch {
        qrFailed.value = true;
    }
});

function checkoutLoaded(event) {
    const location = event.target.contentDocument?.location;
    if (location?.pathname === '/wallet' && new URLSearchParams(location.search).get('np_order') === props.checkout.orderId) {
        emit('close');
    }
}

let interval;
function tick() { now.value = Date.now(); }
onMounted(() => {
    interval = setInterval(tick, 1000);
    document.addEventListener('visibilitychange', tick);
});
onUnmounted(() => {
    clearInterval(interval);
    document.removeEventListener('visibilitychange', tick);
});
</script>

<style scoped>
.checkout-viewport {
    height: var(--app-viewport-height, 100dvh);
    padding-top: max(.75rem, var(--mobile-safe-top, env(safe-area-inset-top, 0px)));
    padding-bottom: max(.75rem, var(--mobile-safe-bottom, env(safe-area-inset-bottom, 0px)));
}
</style>
