<template>
    <div v-if="loading" role="status" class="space-y-3">
        <span class="sr-only">{{ $t('labels.loading') }}</span>
        <div class="skeleton h-36 rounded-xl"></div>
        <div class="skeleton h-56 rounded-xl"></div>
    </div>
    <WalletVirtualCards v-else-if="wallet?.virtual_cards && route.query.action === 'virtual-cards'"
        :card-revision="cardRevision" :wallet-store="walletStore" @deposit="openCardDeposit" />
    <template v-else>
        <div v-if="wallet" class="space-y-3">
            <WalletBalance :formatted-balance="wallet.balance.formatted" :address="wallet.wallet_number" />
            <WalletActions :active="panel" :virtual-cards="wallet.virtual_cards" @open="setPanel" />
            <WalletReward v-if="wallet.reward_progress" :progress="wallet.reward_progress" :claim-reward="claimReward" />
        </div>
        <div v-else class="rounded-xl border border-bord-pr p-3">
            <p class="mb-2 text-par-s text-lab-sc" role="status">{{ $t('wallet.load_failed') }}</p>
            <WalletButton :label="$t('wallet.try_again')" @click="load" />
        </div>
        <section id="transactions" class="mt-5">
            <h2 class="mb-2 flex items-center gap-2 text-par-l font-medium text-lab-pr">
                <SvgIcon name="receipt" type="line" classes="size-5 text-lab-sc" aria-hidden="true" />
                {{ $t('wallet.transactions_history') }}
            </h2>
            <div v-if="groups.length" class="space-y-3">
                <section v-for="group in groups" :key="group.key">
                    <h3 class="mb-1 px-1 text-par-s font-medium text-lab-sc">{{ $t(group.label) }}</h3>
                    <div class="divide-y divide-bord-pr overflow-hidden rounded-xl border border-bord-pr bg-bg-pr">
                        <WalletTransactionRow v-for="transaction in group.items" :key="transaction.id" :transaction="transaction"
                            @select="selectedTransaction = $event" />
                    </div>
                </section>
            </div>
            <p v-else class="rounded-xl border border-bord-pr px-3 py-4 text-par-s text-lab-sc">{{ $t('empty_state.wallet.transactions') }}</p>
        </section>
    </template>

    <WalletDeposit v-if="wallet && panel === 'deposit'" :wallet-store="walletStore" :campaign-id="campaignDepositId" :notice="depositNotice" @close="closeDeposit" @checkout="trackCheckout" />
    <WalletCryptoCheckout v-if="checkout" :checkout="checkout" @close="closeCheckout" />
    <WalletTransfer v-if="wallet && panel === 'transfer'" :wallet-store="walletStore" @close="panel = ''" />
    <WalletInfo v-if="wallet && panel === 'info'" :address="wallet.wallet_number" :currency="wallet.currency" @close="panel = ''" />
    <WalletTransactionDetails v-if="selectedTransaction" :transaction="selectedTransaction" @close="closeTransaction" />
</template>

<script setup>
import { computed, defineAsyncComponent, onMounted, onUnmounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useInstantRevalidation } from '@/kernel/vue/composables/instant-revalidation/index.js';
import SvgIcon from '@/kernel/vue/components/icons/SvgIcon.vue';
import WalletActions from './WalletActions.vue';
import WalletBalance from './WalletBalance.vue';
import WalletButton from './WalletButton.vue';
import WalletReward from './WalletReward.vue';
import WalletTransactionRow from './WalletTransactionRow.vue';

const WalletCryptoCheckout = defineAsyncComponent(() => import('./WalletCryptoCheckout.vue'));
const WalletDeposit = defineAsyncComponent(() => import('./WalletDeposit.vue'));
const WalletTransfer = defineAsyncComponent(() => import('./WalletTransfer.vue'));
const WalletVirtualCards = defineAsyncComponent(() => import('./WalletVirtualCards.vue'));
const WalletInfo = defineAsyncComponent(() => import('./WalletInfo.vue'));
const WalletTransactionDetails = defineAsyncComponent(() => import('./WalletTransactionDetails.vue'));

const props = defineProps({ walletStore: { type: Object, required: true } });
const route = useRoute();
const router = useRouter();
const loading = ref(true);
const panel = ref('');
const selectedTransaction = ref(null);
const campaignDepositId = ref(null);
const depositNotice = ref('');

function openCardDeposit(notice = '') {
    depositNotice.value = notice;
    panel.value = 'deposit';
}

function setPanel(action) {
    if (action === 'virtual-cards' || route.query.action === 'virtual-cards') {
        const query = { ...route.query };
        delete query.card_dialog;
        if (action) query.action = action;
        else delete query.action;
        const navigate = action ? router.push : router.replace;
        navigate({ path: route.path, query });
    }
    panel.value = action === 'virtual-cards' ? '' : action;
}

function goBack() {
    if (route.query.action === 'virtual-cards') {
        setPanel('');
        return;
    }

    router.back();
}

defineExpose({ goBack });

function closeDeposit() {
    panel.value = '';
    depositNotice.value = '';
    if (route.query.action === 'virtual-cards') cardRevision.value++;
    if (!campaignDepositId.value) return;

    campaignDepositId.value = null;
    const query = { ...route.query };
    delete query.action;
    delete query.campaign_id;
    router.replace({ path: route.path, query, hash: route.hash });
}
const handledPayment = ref('');
const wallet = computed(() => props.walletStore.walletData);
const groups = computed(() => [
    { key: 'today', label: 'wallet.today' },
    { key: 'thisWeek', label: 'wallet.this_week' },
    { key: 'thisMonth', label: 'wallet.this_month' },
    { key: 'other', label: 'wallet.other' },
].map(group => ({ ...group, items: props.walletStore.transactions?.[group.key] ?? [] })).filter(group => group.items.length));

const processingBinance = computed(() => groups.value.some(group => group.items.some(item => item.binance_processing)));
let processingTimer;
let retryTimer;
let retryCount = 0;
let disposed = false;
let processingRequest = false;
let listener;
let activeViewer;
let dirty = false;
const cardRevision = ref(0);
let cardRefreshTimer;
function cardChanged() {
    if (cardRefreshTimer || disposed) return;
    cardRefreshTimer = setTimeout(() => {
        cardRefreshTimer = null;
        cardRevision.value++;
        dirty = true;
        refreshProcessing();
    }, 250);
}
let lastCheck = 0;
const checkout = ref(null);

function trackCheckout(payment) {
    closeDeposit();
    checkout.value = {
        orderId: payment.order_id, url: payment.checkout_url, quote: payment.quote,
        deadline: Date.now() + (payment.quote?.expires_at - payment.server_time - 2) * 1000,
        processing: false,
    };
    depositChanged();
}

function closeCheckout() {
    checkout.value = null;
    depositChanged();
}

const nowPaymentsPending = computed(() => groups.value.some(group => group.items.some(item =>
    item.nowpayments && item.status?.key === 'pending' && !item.nowpayments.review)));

function bindDeposits() {
    const viewer = wallet.value?.viewer_id;
    if (listener && viewer === activeViewer) return;
    listener?.stopListening('.wallet.deposit.changed', depositChanged);
    listener?.stopListening('.wallet.card.changed', cardChanged);
    activeViewer = viewer;
    listener = viewer && window.ColibriBRD?.private('App.Models.User.' + viewer);
    listener?.listen('.wallet.deposit.changed', depositChanged);
    listener?.listen('.wallet.card.changed', cardChanged);
}

function depositChanged() {
    dirty = true;
    refreshProcessing();
}

watch(() => wallet.value?.viewer_id, bindDeposits);

// Compare decimal strings without rounding away small differences in crypto amounts.
function normalizeAmount(value) {
    return String(value).replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, '');
}

function syncSelectedTransaction() {
    const current = selectedTransaction.value;
    const items = groups.value.flatMap(group => group.items);
    const orders = new Map(items.filter(item => item.nowpayments).map(item => [item.tnx_id, item]));
    const active = orders.get(checkout.value?.orderId);
    const receipt = current?.nowpayments && orders.get(current.tnx_id);
    const posted = active?.status?.detail_key === 'completed';
    const receiptPosted = current?.status?.key === 'pending' && receipt?.status?.detail_key === 'completed';
    if (posted) {
        checkout.value = null;
    } else if (active && (active.status?.key !== 'pending' || active.nowpayments.review)) {
        checkout.value = null;
        selectedTransaction.value = active;
    } else if (active && checkout.value.quote) {
        const { quote } = checkout.value;
        const receipt = active.nowpayments;
        if (active.status.detail_key === 'processing' || Number(receipt.actually_paid) > 0) {
            checkout.value.processing = true;
        } else if (receipt.payment_id !== quote.payment_id || receipt.currency !== quote.code
            || (receipt.pay_amount && normalizeAmount(receipt.pay_amount) !== normalizeAmount(quote.amount))) {
            // Let the hosted invoice take over if the original estimate changed.
            checkout.value.quote = null;
        }
    }
    if (receiptPosted) {
        closeTransaction();
    } else if (receipt) {
        selectedTransaction.value = receipt;
    } else if (current && !current.nowpayments) {
        selectedTransaction.value = items.find(item => current.binance_order_id
            ? item.binance_order_id === current.binance_order_id : item.id === current.id) ?? null;
    }
    if (posted || receiptPosted) {
        toastSuccess(__t('toast.wallet.deposit.success'));
        if (route.query.action === 'deposit' && !panel.value) {
            const query = { ...route.query };
            delete query.action;
            router.replace({ path: route.path, query, hash: route.hash });
        }
    }
}

async function refreshProcessing() {
    if ((document.hidden && !checkout.value) || loading.value || processingRequest || disposed) return;
    if (!dirty && !processingBinance.value && ((!checkout.value && !nowPaymentsPending.value) || Date.now() - lastCheck < 3800)) return;
    dirty = false;
    lastCheck = Date.now();
    processingRequest = true;
    try {
        await props.walletStore.fetchTransactions();
        if (disposed) return;
        syncSelectedTransaction();
        await props.walletStore.fetchWalletData({ silent: true });
    } catch {
        // The next refresh retries and preserves the last valid view.
    } finally {
        processingRequest = false;
    }
}

async function refresh() {
    const results = await Promise.allSettled([props.walletStore.fetchWalletData(), props.walletStore.fetchTransactions()]);
    const failure = results.find(result => result.status === 'rejected');
    if (disposed) return;
    clearTimeout(retryTimer);
    if (!failure) {
        retryCount = 0;
        return;
    }

    // Only replay the two read requests. Never resubmit a deposit or transfer.
    const transient = results.some(result => result.status === 'rejected'
        && (!result.reason?.response || [502, 503, 504].includes(result.reason.response.status)));
    if (transient && retryCount < 3) {
        retryTimer = setTimeout(async () => {
            await refresh();
            if (!disposed) syncSelectedTransaction();
        }, 5000 * 2 ** retryCount++);
        return;
    }
    toastError(failure.reason?.response?.data?.message || __t('wallet.load_failed'));
}

async function load() {
    loading.value = true;
    try {
        await refresh();
    } finally {
        loading.value = false;
    }
}

async function claimReward() {
    try {
        await props.walletStore.claimReward();
        toastSuccess(__t('wallet.reward_claim_success'));
    } catch (error) {
        toastError(error?.response?.data?.message || __t('wallet.reward_claim_failed'));
        await Promise.allSettled([props.walletStore.fetchWalletData({ silent: true })]);
    }
}

onMounted(async () => {
    await load();
    bindDeposits();
    window.addEventListener('colibri:ws-status', bindDeposits);
    processingTimer = setInterval(refreshProcessing, 1000);
    if (route.hash === '#transactions') document.getElementById('transactions')?.scrollIntoView();
});
onUnmounted(() => {
    disposed = true;
    clearTimeout(retryTimer);
    clearInterval(processingTimer);
    clearTimeout(cardRefreshTimer);
    window.removeEventListener('colibri:ws-status', bindDeposits);
    listener?.stopListening('.wallet.deposit.changed', depositChanged);
    listener?.stopListening('.wallet.card.changed', cardChanged);
});
useInstantRevalidation(async (reason) => {
    if (loading.value || processingRequest || processingBinance.value) return;
    if (reason === 'interval') {
        if (nowPaymentsPending.value) return;
        if (document.hidden) return;
        const pending = groups.value.some(group => group.items.some(item => item.status?.key === 'pending'));
        if (pending || (wallet.value?.virtual_cards && localStorage.getItem('wallet:virtual-card:' + wallet.value.wallet_number))) {
            await props.walletStore.fetchTransactions();
            syncSelectedTransaction();
        }
        await props.walletStore.fetchWalletData({ silent: true });
        return;
    }
    await refresh();
    syncSelectedTransaction();
}, { routeKey: () => route.path, minDelay: 1500, interval: 15000 });

watch([loading, () => route.query.action, () => route.query.campaign_id], ([isLoading, requested, campaign]) => {
    if (isLoading) return;
    const action = String(requested || '').toLowerCase();
    campaignDepositId.value = action === 'deposit' && typeof campaign === 'string' && /^[1-9][0-9]*$/.test(campaign)
        ? campaign : null;
    if (action === 'deposit' || action === 'transfer') panel.value = action;
});

function clearPaymentQuery() {
    const query = { ...route.query };
    delete query.payment;
    delete query.np_order;
    return router.replace({ path: route.path, query, hash: route.hash });
}

function closeTransaction() {
    selectedTransaction.value = null;
    if (route.name === 'wallet_index' && route.query.np_order) clearPaymentQuery();
}

watch([loading, () => route.query.payment], async ([isLoading, requested]) => {
    if (isLoading) return;
    const status = String(requested || '').toLowerCase();
    if (!status) {
        handledPayment.value = '';
        return;
    }
    if (handledPayment.value === status) return;
    handledPayment.value = status;
    const orderId = route.query.np_order;
    await refresh();
    if (orderId) {
        const entry = groups.value.flatMap(group => group.items).find(item => item.nowpayments && item.tnx_id === orderId);
        if (entry?.status?.detail_key === 'completed') toastSuccess(__t('toast.wallet.deposit.success'));
        else if (entry) {
            // The layout keys the wallet by fullPath. Clean the URL after dismissal to keep this dialog mounted.
            selectedTransaction.value = entry;
            return;
        }
    } else {
        if (['success', 'pending'].includes(status)) toastSuccess(__t('toast.wallet.deposit.' + status));
        if (['cancelled', 'failed'].includes(status)) toastError(__t('toast.wallet.deposit.' + status));
    }
    if (route.name === 'wallet_index' && route.query.payment === requested) {
        await clearPaymentQuery();
    }
});
</script>
