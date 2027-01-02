<template>
    <WalletDialog :title="$t('wallet.deposit_money')" icon="coins-stacked-01" :busy="submitting" @close="$emit('close')">
        <form :id="formId" @submit.prevent="submit">
            <fieldset :disabled="submitting" class="min-w-0 space-y-4">
                <p v-if="notice" class="text-par-s text-lab-pr" role="status">{{ notice }}</p>
                <WalletField v-model="amount" decimal icon="coins-stacked-01" :label="$t('wallet.deposit_amount')"
                    :placeholder="amountPlaceholder" :errors="amountErrors">
                    {{ $t('wallet.deposit_amount_limits', { min_amount: min, max_amount: max }) }}
                </WalletField>
                <fieldset class="min-w-0" :aria-describedby="providerErrors.length ? formId + '-provider-error' : undefined">
                    <legend class="mb-1 flex items-center gap-2 text-par-m text-lab-pr">
                        <SvgIcon name="credit-card-up" type="line" classes="size-4 text-lab-sc" aria-hidden="true" />
                        {{ $t('labels.provider') }}
                    </legend>
                    <p v-if="loading" class="py-2 text-par-s text-lab-sc" role="status">{{ $t('labels.loading') }}</p>
                    <p v-else-if="!providers.length" class="py-2 text-par-s text-lab-sc" role="status">{{ $t('wallet.no_payment_providers') }}</p>
                    <div v-else class="space-y-1">
                        <label v-for="provider in providers" :key="provider.id"
                            class="flex min-h-11 cursor-pointer items-center gap-3 rounded-lg border px-3 py-2 has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-brand-900"
                            :class="selected === provider.id ? 'border-edge-pr bg-fill-qt' : 'border-transparent hover:bg-fill-fv'">
                            <input v-model="selected" class="sr-only" type="radio" :name="formId + '-provider'" :value="provider.id" @change="providerErrors = []">
                            <span v-if="provider.id === 'nowpayments'" class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg bg-fill-qt text-lab-pr">
                                <SvgIcon name="coins-stacked-01" type="line" classes="size-5" aria-hidden="true" />
                            </span>
                            <img v-else-if="provider.logo" :src="provider.logo" alt="" class="size-8 shrink-0 rounded-md bg-bg-pr object-contain p-0.5">
                            <SvgIcon v-else name="credit-card-up" type="line" classes="size-5 shrink-0 text-lab-sc" aria-hidden="true" />
                            <span class="min-w-0 flex-1 wrap-anywhere text-par-m">{{ provider.id === 'nowpayments' ? $t('wallet.crypto') : provider.name }}</span>
                            <span class="inline-flex size-4 shrink-0 items-center justify-center rounded-full border" :class="selected === provider.id ? 'border-lab-pr2' : 'border-edge-pr'" aria-hidden="true">
                                <SvgIcon v-if="selected === provider.id" name="check" classes="size-3" />
                            </span>
                        </label>
                    </div>
                    <p v-if="providerErrors.length" :id="formId + '-provider-error'" class="mt-1 text-par-s text-red-900" role="alert">{{ providerErrors[0] }}</p>
                </fieldset>
                <section v-if="selected === 'nowpayments'" class="rounded-xl border border-bord-pr p-3 text-par-s text-lab-sc">
                    <fieldset class="mb-4 min-w-0">
                        <legend class="mb-2 font-medium text-lab-pr">{{ $t('wallet.crypto_network') }}</legend>
                        <p v-if="loadingCoins" role="status">{{ $t('labels.loading') }}</p>
                        <button v-else-if="!coins.length" type="button" class="min-h-11 underline" @click="loadCoins">
                            {{ $t('wallet.crypto_retry') }}
                        </button>
                        <div v-else class="grid gap-2">
                            <label v-for="coin in coins" :key="coin.code"
                                class="flex cursor-pointer items-center justify-between gap-2 rounded-xl border px-3 py-2.5 has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-brand-900"
                                :class="currency === coin.code ? 'border-brand-900 bg-fill-qt' : 'border-bord-pr hover:bg-fill-fv'">
                                <input v-model="currency" required type="radio" class="sr-only" :name="formId + '-coin'"
                                    :value="coin.code" @change="providerErrors = []">
                                <WalletCoin :coin="coin" />
                                <span class="inline-flex size-5 shrink-0 items-center justify-center rounded-full border"
                                    :class="currency === coin.code ? 'border-brand-900 bg-brand-900 text-white' : 'border-edge-pr'" aria-hidden="true">
                                    <SvgIcon v-if="currency === coin.code" name="check" type="solid" classes="size-3.5" />
                                </span>
                            </label>
                        </div>
                    </fieldset>
                    <dl class="space-y-1.5 tabular-nums" aria-live="polite">
                        <div class="flex justify-between gap-3"><dt>{{ $t('wallet.wallet_credit') }}</dt><dd class="text-lab-pr">USD {{ usd(principal) }}</dd></div>
                        <div class="flex justify-between gap-3"><dt>{{ $t('wallet.gateway_charge') }}</dt><dd>USD {{ usd(charge) }}</dd></div>
                        <div class="flex justify-between gap-3 border-t border-bord-pr pt-2 font-medium text-lab-pr">
                            <dt>{{ $t('wallet.crypto_total') }}</dt><dd>USD {{ usd(principal + charge) }}</dd>
                        </div>
                    </dl>
                    <p class="mt-2">{{ $t('wallet.crypto_instructions') }}</p>
                </section>
                <p class="text-par-s leading-relaxed text-lab-sc" v-html="$t('wallet.tos_agree', { tos_link: $getRoute('terms_of_use') })"></p>
            </fieldset>
        </form>
        <template #footer>
            <WalletButton secondary :label="$t('labels.cancel')" :disabled="submitting" @click="$emit('close')" />
            <WalletButton type="submit" :form="formId" icon="coins-stacked-01" :label="$t('labels.continue')" :busy="submitting" :disabled="!valid" />
        </template>
    </WalletDialog>
</template>

<script setup>
import { computed, onMounted, ref, useId, watch } from 'vue';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
import SvgIcon from '@/kernel/vue/components/icons/SvgIcon.vue';
import WalletCoin from './WalletCoin.vue';
import WalletButton from './WalletButton.vue';
import WalletDialog from './WalletDialog.vue';
import WalletField from './WalletField.vue';

const props = defineProps({
    walletStore: { type: Object, required: true },
    campaignId: { type: String, default: null },
    notice: { type: String, default: '' },
});
const emit = defineEmits(['close', 'checkout']);
const formId = useId();
const loading = ref(true);
const submitting = ref(false);
const amount = ref(props.campaignId ? String(embedder('config.wallet.deposit.campaign_min_amount', 1)) : '');
const selected = ref(null);
const amountErrors = ref([]);
let nowPaymentsRequest;
const currency = ref('');
const coins = ref([]);
const loadingCoins = ref(false);

async function loadCoins() {
    if (loadingCoins.value || coins.value.length) return;
    loadingCoins.value = true;
    try {
        const response = await colibriAPI().wallet().getFrom('nowpayments/currencies');
        coins.value = response.data.data;
    } catch {
        coins.value = [];
    } finally {
        loadingCoins.value = false;
    }
}

watch(selected, provider => {
    if (provider === 'nowpayments') loadCoins();
});
const providerErrors = ref([]);
const providers = computed(() => props.campaignId
    ? (props.walletStore.paymentProviders ?? []).filter(provider => provider.id === 'stripe')
    : props.walletStore.paymentProviders);
const amountPlaceholder = computed(() => `0.00 ${props.walletStore.walletData?.currency?.symbol || ''}`.trim());
const min = computed(() => Number(providers.value.find(provider => provider.id === selected.value)?.min_amount ?? (props.campaignId
    ? embedder('config.wallet.deposit.campaign_min_amount', 1)
    : embedder('config.wallet.deposit.min_amount', 0))));
const selectedProvider = computed(() => providers.value.find(p => p.id === selected.value));
const max = computed(() => Number(selectedProvider.value?.max_amount ?? embedder('config.wallet.deposit.max_amount', 1000000)));
const cents = value => Math.round(Number(value || 0) * 100);
const usd = value => (value / 100).toFixed(2);
const principal = computed(() => Number(amount.value) > 0 && Number(amount.value) <= max.value ? cents(amount.value) : 0);
const charge = computed(() => cents(selectedProvider.value?.fixed_charge)
    + Math.round(principal.value * cents(selectedProvider.value?.percent_charge) / 10000));
const valid = computed(() => {
    const value = Number(amount.value);
    if (selected.value === 'nowpayments' && !currency.value) return false;
    return !loading.value && (selected.value !== 'nowpayments' || /^\d+(?:\.\d{1,2})?$/.test(amount.value)) && amount.value.trim() && Number.isFinite(value) && value >= min.value && value <= max.value
        && providers.value.some(provider => provider.id === selected.value);
});

watch(amount, () => { amountErrors.value = []; });

onMounted(async () => {
    try {
        await props.walletStore.fetchPaymentProviders();
        selected.value = providers.value[0]?.id ?? null;
    } catch (error) {
        toastError(error.response?.data?.message || error.message);
    } finally {
        loading.value = false;
    }
});

async function submit() {
    if (submitting.value || !valid.value) return;
    submitting.value = true;
    amountErrors.value = [];
    providerErrors.value = [];
    try {
        if (selected.value === 'nowpayments') {
            if (nowPaymentsRequest?.amount !== Number(amount.value) || nowPaymentsRequest.currency !== currency.value) {
                nowPaymentsRequest = { amount: Number(amount.value), currency: currency.value, id: crypto.randomUUID() };
            }
        }
        const response = await props.walletStore.createDepositPayment({
            ...(selected.value === 'nowpayments' ? { request_id: nowPaymentsRequest.id, pay_currency: currency.value } : {}),
            amount: amount.value,
            provider: selected.value,
            ...(props.campaignId ? { campaign_id: props.campaignId } : {}),
        });
        const payment = response.data.data;
        if (payment?.is_hosted_checkout && payment.checkout_url) {
            if (selected.value === 'nowpayments' && payment.order_id) {
                emit('checkout', payment);
            } else {
                window.location.href = payment.checkout_url;
            }
            return;
        }
        await Promise.allSettled([props.walletStore.fetchWalletData(), props.walletStore.fetchTransactions()]);
        toastSuccess(__t('toast.wallet.deposit.success'));
        emit('close');
    } catch (error) {
        const response = error.response?.data;
        amountErrors.value = response?.errors?.amount ?? [];
        providerErrors.value = response?.errors?.provider ?? [];
        if (response?.message) toastError(response.message);
    } finally {
        submitting.value = false;
    }
}
</script>
