<template>
    <section class="space-y-4" aria-labelledby="virtual-cards-title">
        <header class="flex flex-wrap items-center justify-between gap-2">
            <div class="flex items-center gap-2">
                <WalletButton :label="$t('virtual_cards.back')" secondary @click="$emit('close')" />
                <h2 id="virtual-cards-title" class="text-par-l font-medium text-lab-pr">{{ $t('virtual_cards.title') }}</h2>
            </div>
            <WalletButton v-if="cards.length && canStart" :label="$t('virtual_cards.create')" @click="openCreate" />
        </header>
        <p v-if="error" role="alert" class="rounded-xl border border-bord-pr p-3 text-par-s text-lab-pr">{{ error }}</p>
        <p v-if="loading" class="skeleton h-40 rounded-xl" role="status"><span class="sr-only">{{ $t('labels.loading') }}</span></p>
        <WalletButton v-else-if="!settings" :label="$t('wallet.try_again')" @click="load()" />
        <div v-else-if="!selected" class="mx-auto max-w-md space-y-3 bg-bg-pr pb-4 text-center text-lab-pr">
            <VirtualCardFace portrait />
            <p class="mx-auto w-fit rounded-full bg-fill-qt px-4 py-1.5 text-sm font-medium">{{ $t('virtual_cards.design_free') }}</p>
            <dl class="space-y-2 px-1 pt-2 text-left text-sm text-lab-sc">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <dt>{{ $t('virtual_cards.monthly_limit') }}</dt>
                    <dd class="font-medium tabular-nums text-lab-pr">{{ usd(settings.max_limit_cents) }}</dd>
                </div>
                <div class="flex flex-wrap items-center justify-between gap-x-2">
                    <dt class="flex items-center">{{ balanceLabel(settings.provider_mode) }}<WalletBalanceToggle v-model="visible" /></dt>
                    <dd class="font-medium tabular-nums text-lab-pr">{{ balance(settings.available_cents) }}</dd>
                </div>
                <div class="flex flex-wrap items-center justify-between gap-2 border-t border-bord-pr pt-3 text-base font-medium text-lab-pr">
                    <dt>{{ $t('virtual_cards.fee_label') }}</dt>
                    <dd class="text-xl font-semibold tabular-nums">{{ usd(settings.fee_cents) }}</dd>
                </div>
            </dl>
            <p v-if="settings.provider_mode === 'test'" class="text-sm text-lab-sc">{{ $t('virtual_cards.test_fee_note') }}</p>
            <WalletButton class="apply-card w-full" :disabled="!canStart" :aria-describedby="orderingMessage ? 'card-order-status' : undefined"
                :label="$t('virtual_cards.apply', { amount: usd(settings.fee_cents) })" @click="openCreate" />
            <p v-if="orderingMessage" id="card-order-status" role="status" class="text-sm text-lab-sc">{{ orderingMessage }}</p>
        </div>
        <div v-else class="cards-layout">
            <nav v-if="cards.length > 1" class="cards-picker min-w-0" :aria-label="$t('virtual_cards.choose')">
                <label class="cards-select block text-par-s text-lab-sc">
                    {{ $t('virtual_cards.choose') }}
                    <select :value="selectedId" class="card-field border border-bord-pr bg-fill-fv text-lab-pr" @change="selectCard($event.target.value)">
                        <option v-for="card in cards" :key="card.id" :value="card.id">{{ cardLabel(card) }}</option>
                    </select>
                </label>
            </nav>
            <div class="dashboard">
                <div class="min-w-0 space-y-4 rounded-2xl border border-bord-pr bg-bg-pr p-4">
                    <VirtualCardFace :card="selected" :portrait="selected.status === 'processing'"
                        :issuing="selected.id === newCardId && selected.status === 'active'" />
                    <div class="grid grid-cols-2 gap-2">
                        <WalletButton icon="eye" :label="$t('virtual_cards.view_details')" :disabled="selected.status !== 'active'" @click="openDialog('reveal')" />
                        <WalletButton icon="settings-01" :label="$t('virtual_cards.dialog_more')" @click="openDialog('more')" />
                    </div>
                    <div class="space-y-1">
                        <p class="wrap-anywhere text-par-m font-medium text-lab-pr">{{ selected.nickname }}</p>
                        <p class="text-par-s text-lab-sc" role="status">{{ $t('virtual_cards.status_' + selected.status) }} · {{ $t('virtual_cards.purpose_' + selected.purpose) }}<template v-if="selected.provider_mode === 'test'"> · {{ $t('virtual_cards.mode_test') }}</template></p>
                        <p v-if="selected.message" class="text-par-s text-lab-sc">{{ selected.message }}</p>
                    </div>
                    <div class="space-y-2 border-t border-bord-pr pt-4 text-sm">
                        <div class="flex items-center justify-between gap-2">
                            <p class="text-lab-sc">{{ $t('virtual_cards.spendable') }}</p>
                            <WalletBalanceToggle v-model="visible" />
                        </div>
                        <p class="text-2xl font-semibold tabular-nums">{{ balance(selected.status === 'active' ? details.spendable_cents : 0) }}</p>
                        <p class="text-lab-sc">{{ balanceLabel(selected.provider_mode) }} · {{ balance(details.available_cents) }}</p>
                        <p>{{ $t('virtual_cards.interval_' + selected.interval) }} · {{ remaining == null ? '—' : usd(used) }} / {{ usd(selected.limit_cents) }}</p>
                        <div v-if="remaining != null" class="flex items-center gap-2">
                            <progress class="h-2 min-w-0 flex-1 accent-indigo-500" :aria-label="$t('virtual_cards.spent_against_limit')" :value="used" :max="selected.limit_cents"></progress>
                            <span>{{ spentPercent }}</span>
                        </div>
                        <p v-if="resetsAt" class="text-lab-sc">{{ $t('virtual_cards.resets', { time: dateLabel(resetsAt) }) }}</p>
                    </div>
                </div>
                <section id="card-activity" class="space-y-2 rounded-xl border border-bord-pr bg-bg-pr p-4" aria-labelledby="card-activity-title">
                    <div v-if="chart.some(month => month.amount)" class="chart mb-4">
                        <p class="text-sm text-lab-sc">{{ $t('virtual_cards.chart') }}</p>
                        <div class="flex h-28 items-end gap-2">
                            <div v-for="month in chart" :key="month.period" class="min-w-0 flex-1 rounded-t bg-fill-qt"
                                :title="month.period + ' · ' + usd(month.amount)" :style="{ height: month.height, backgroundColor: month.amount ? '#7164dc' : undefined }"></div>
                        </div>
                        <div class="flex justify-between text-xs text-lab-sc"><span>{{ chart[0].period }}</span><span>{{ chart[11].period }}</span></div>
                    </div>
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h3 id="card-activity-title" tabindex="-1" class="text-base font-medium">{{ $t('virtual_cards.activity') }}</h3>
                        <WalletButton secondary :label="$t('virtual_cards.filter')" @click="openDialog('filter')" />
                    </div>
                    <p v-if="activityError" role="alert" class="text-par-s text-lab-sc">{{ activityError }}</p>
                    <p v-else-if="!items.length" class="text-par-s text-lab-sc">{{ activityBusy ? $t('labels.loading') : $t('virtual_cards.no_activity') }}</p>
                    <ul v-else class="divide-y divide-bord-pr">
                        <li v-for="(item, index) in items" :key="item.id" class="py-2 text-sm">
                            <p v-if="day(item) !== day(items[index - 1])" class="py-2 text-xs text-lab-sc">{{ day(item) }}</p>
                            <button type="button" class="flex min-h-11 w-full items-center justify-between gap-2 text-left" @click="receipt = item; openDialog('receipt')">
                                <span class="min-w-0 wrap-anywhere">{{ item.merchant || $t('virtual_cards.activity') }}</span>
                                <span class="text-right tabular-nums">{{ amountLabel(item) }}
                                    <span class="block text-xs text-lab-sc">{{ statusLabel(item) }}</span>
                                </span>
                            </button>
                        </li>
                    </ul>
                    <WalletButton v-if="hasMore || activityError" :label="$t(activityError ? 'wallet.try_again' : 'virtual_cards.load_more')"
                        :busy="activityBusy" @click="loadActivity(page + 1)" />
                </section>
            </div>
        </div>
    </section>

    <WalletDialog v-if="dialog" :title="$t('virtual_cards.dialog_' + dialog)" icon="credit-card-up"
        :busy="busy" bottom-sheet @close="closeDialog">
        <p v-if="dialogError" role="alert" class="mb-3 text-par-s text-lab-pr">{{ dialogError }}</p>

        <div v-if="dialog === 'create'" class="space-y-4 text-sm">
            <VirtualCardFace />
            <div class="rounded-xl border border-bord-pr">
                <WalletRow icon="credit-card-up" :label="$t('virtual_cards.virtual')" :description="usd(quotedLimit) + ' · ' + $t('virtual_cards.interval_MONTHLY')" />
                <WalletRow actionable icon="pencil-line" :label="$t('virtual_cards.dialog_billing')" :description="address(form.billing) || $t('virtual_cards.add_address')" @click="editBilling" />
            </div>
            <p v-if="draft" class="wrap-anywhere">{{ $t('virtual_cards.nickname') }} · {{ form.nickname }}</p>
            <div class="flex items-center justify-between gap-2">
                <p>{{ balanceLabel(quotedMode) }} · {{ balance(settings.available_cents) }}</p>
                <WalletBalanceToggle v-model="visible" />
            </div>
            <p v-if="quotedMode === 'test'" class="text-lab-sc">{{ $t('virtual_cards.test_fee_note') }}</p>
            <p class="font-medium">{{ $t('virtual_cards.order_fee', { amount: usd(quotedFee) }) }}</p>
            <p v-if="short" role="status">{{ $t('virtual_cards.balance_low') }}</p>
            <p v-else class="text-lab-sc">{{ $t('virtual_cards.after_fee', { amount: balance(settings.available_cents - quotedFee) }) }}</p>
        </div>
        <form v-else-if="dialog === 'billing'" id="billing-form" ref="billingForm" class="space-y-4" @submit.prevent="saveBilling">
            <VirtualCardBilling v-model="form.billing" :countries="settings.countries" :errors="fields" :disabled="busy" />
            <label class="block text-sm">{{ $t('virtual_cards.nickname') }}
                <input v-model.trim="form.nickname" :placeholder="form.billing.name" maxlength="50" class="card-field border border-bord-pr bg-fill-fv text-lab-pr"
                    :aria-invalid="fields.nickname ? 'true' : undefined" :aria-describedby="fields.nickname ? 'nickname-error' : undefined">
                <span v-if="fields.nickname" id="nickname-error" role="alert" class="block text-sm text-lab-pr">{{ fields.nickname[0] }}</span>
            </label>
        </form>
        <div v-else-if="dialog === 'address'" class="wrap-anywhere">{{ address(details.billing) }}</div>
        <div v-else-if="dialog === 'filter'" class="space-y-4">
            <label class="block">{{ $t('virtual_cards.merchant') }}
                <input v-model.trim="search" type="search" maxlength="80" class="card-field border border-bord-pr bg-fill-fv">
            </label>
            <select v-model="filter" :aria-label="$t('wallet.transaction_status')" class="card-field border border-bord-pr bg-bg-pr">
                <option value="">{{ $t('virtual_cards.mode_all') }}</option>
                <option v-for="state in states" :key="state" :value="state">{{ $t('virtual_cards.tx_' + state) }}</option>
            </select>
        </div>
        <div v-else-if="dialog === 'receipt'" class="space-y-2 wrap-anywhere text-sm">
            <p>{{ receipt.merchant }} · •••• {{ selected.last_four }}</p>
            <p class="text-2xl">{{ amountLabel(receipt) }}</p>
            <p>{{ statusLabel(receipt) }} · {{ receipt.occurred_at ? dateLabel(receipt.occurred_at) : '—' }}</p>
            <p v-if="receipt.debited_cents">{{ $t('virtual_cards.ledger_purchase') }} · {{ usd(receipt.debited_cents) }}</p>
            <p v-if="receipt.credited_cents">{{ $t('virtual_cards.ledger_refund') }} · {{ usd(receipt.credited_cents) }}</p>
            <p>{{ $t('virtual_cards.reference') }} · {{ receipt.id.replace(/^live:/, '') }}</p>
        </div>
        <div v-else-if="dialog === 'controls'" class="space-y-2">
            <p>{{ $t('virtual_cards.interval_MONTHLY') }} · {{ usd(selected.limit_cents) }}</p>
            <p>{{ $t('virtual_cards.remaining') }} · {{ remaining == null ? '—' : usd(remaining) }}</p>
            <p v-if="resetsAt">{{ $t('virtual_cards.resets', { time: dateLabel(resetsAt) }) }}</p>
        </div>
        <form v-else-if="dialog === 'limits'" id="virtual-card-form" class="space-y-3" @submit.prevent="submitForm">
            <fieldset :disabled="busy" class="space-y-3">
                <label class="block">{{ $t('virtual_cards.limit_usd') }}
                    <input v-model="form.limit" type="number" min="0.01" :max="settings.max_limit_cents / 100" step="0.01" required class="card-field border border-bord-pr bg-fill-fv text-lab-pr">
                    <span v-if="fields.limit_cents" class="field-error">{{ fields.limit_cents[0] }}</span>
                </label>
                <label class="block">{{ $t('virtual_cards.limit_interval') }}
                    <select v-model="form.interval" class="card-field border border-bord-pr bg-fill-fv text-lab-pr">
                        <option v-for="interval in intervals" :key="interval" :value="interval">{{ $t('virtual_cards.interval_' + interval) }}</option>
                    </select>
                </label>
            </fieldset>
        </form>

        <div v-else-if="dialog === 'more'" class="divide-y divide-bord-pr">
            <WalletRow v-if="['active', 'inactive'].includes(selected?.status)" actionable icon="lock-03"
                :label="$t(selected.status === 'active' ? 'virtual_cards.freeze' : 'virtual_cards.unfreeze')" @click="selected.status === 'active' ? changeStatus('freeze') : openDialog('unfreeze')" />
            <WalletRow v-if="['active', 'inactive'].includes(selected?.status)" actionable icon="settings-01" :label="$t('virtual_cards.spending_limit')" @click="selected.company ? openDialog('controls') : openLimits()" />
            <WalletRow v-if="details.billing" actionable icon="info-circle" :label="$t('virtual_cards.dialog_billing')" @click="openDialog('address')" />
            <WalletRow actionable icon="receipt" :label="$t('virtual_cards.activity')" @click="goToActivity" />
            <WalletRow v-if="['active', 'inactive', 'blocked', 'lost', 'stolen'].includes(selected?.status)" actionable icon="trash-04"
                :label="$t('virtual_cards.cancel')" class="cancel-card" @click="openDialog('cancel')" />
            <p v-if="!selected?.replace_available && ['active', 'inactive', 'blocked', 'lost', 'stolen'].includes(selected?.status)" class="px-3 py-2 text-par-s text-lab-sc">
                {{ $t('virtual_cards.replace_support') }}
            </p>
        </div>

        <div v-else-if="dialog === 'reveal'">
            <iframe v-if="revealUrl" :src="revealUrl" title="Airwallex secure card details" referrerpolicy="no-referrer"
                class="w-full rounded-lg border-0 bg-white" :style="{ height: frameHeight + 'px' }" />
            <form v-else id="virtual-card-reveal" @submit.prevent="reveal">
                <label class="block">{{ $t('virtual_cards.password') }}
                    <input v-model="password" type="password" autocomplete="current-password" :disabled="busy" required class="card-field border border-bord-pr bg-fill-fv text-lab-pr">
                    <span v-if="fields.current_password" class="field-error">{{ fields.current_password[0] }}</span>
                </label>
            </form>
        </div>

        <form v-else-if="['cancel','unfreeze'].includes(dialog)" id="manage-form" @submit.prevent="changeStatus(dialog)">
            <p v-if="dialog === 'cancel'" class="mb-4 text-sm">{{ $t('virtual_cards.cancel_confirm', { digits: selected?.last_four ?? '—' }) }}</p>
            <label class="block">{{ $t('virtual_cards.password') }}
                <input v-model="password" type="password" autocomplete="current-password" required class="card-field border border-bord-pr bg-fill-fv text-lab-pr">
            </label>
        </form>
        <p v-else-if="dialog === 'discard'" class="text-par-m text-lab-pr">{{ $t('virtual_cards.discard_confirm') }}</p>

        <template #footer>
            <template v-if="dialog === 'discard'">
                <WalletButton :label="$t('virtual_cards.keep_editing')" @click="dialog = editingDialog" />
                <WalletButton :label="$t('virtual_cards.discard')" @click="dismiss()" />
            </template>
            <template v-else>
                <WalletButton secondary :label="$t(dialog === 'cancel' ? 'virtual_cards.back' : 'labels.close')" @click="closeDialog()" />
                <WalletButton v-if="dialog === 'limits'" type="submit" form="virtual-card-form" :label="$t('virtual_cards.save')" :busy="busy" />
                <WalletButton v-if="dialog === 'billing'" type="submit" form="billing-form" :label="$t('virtual_cards.save')" :busy="busy" />
                <WalletButton v-if="dialog === 'create' && !draft" :label="$t('virtual_cards.add_address')" @click="editBilling" />
                <WalletButton v-else-if="dialog === 'create' && short && quotedMode === 'live'" :label="$t('wallet.deposit_money')" @click="deposit" />
                <WalletButton v-else-if="dialog === 'create'" :disabled="short || !canStart" :label="$t('virtual_cards.pay', { amount: usd(quotedFee) })" :busy="busy" @click="submitForm" />
                <WalletButton v-if="dialog === 'filter'" :label="$t('virtual_cards.filter')" @click="applyFilters" />
                <WalletButton v-if="dialog === 'reveal' && !revealUrl" type="submit" form="virtual-card-reveal"
                    :label="$t('virtual_cards.view_details')" :busy="busy" />
                <WalletButton v-if="['cancel', 'unfreeze'].includes(dialog)" type="submit" form="manage-form" :label="$t('virtual_cards.' + dialog)" :busy="busy" />
            </template>
        </template>
    </WalletDialog>
</template>

<script setup>
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { onBeforeRouteLeave, onBeforeRouteUpdate, useRoute, useRouter } from 'vue-router';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
import VirtualCardFace from './VirtualCardFace.vue';
import VirtualCardBilling from './VirtualCardBilling.vue';
import WalletButton from './WalletButton.vue';
import WalletBalanceToggle from './WalletBalanceToggle.vue';
import WalletDialog from './WalletDialog.vue';
import WalletRow from './WalletRow.vue';

const props = defineProps({ walletStore: Object });
const emit = defineEmits(['close', 'deposit']);
const route = useRoute();
const router = useRouter();

const settings = ref(null);
const selectedId = ref(null);
const newCardId = ref(null);
const visible = ref(!localStorage.getItem('hide_wallet_balance'));
const loading = ref(true);
const error = ref('');
const dialog = ref('');
const dialogError = ref('');
const fields = ref({});
const billingForm = ref(null);
const form = ref({});
const password = ref('');
const busy = ref(false);
const revealUrl = ref('');
const frameHeight = ref(290);
const remaining = ref(null);
const resetsAt = ref(null);
const items = ref([]);
const hasMore = ref(false);
const page = ref(0);
const activityBusy = ref(false);
const activityError = ref('');
const storageKey = 'wallet:virtual-card:' + (props.walletStore.walletData?.wallet_number || '');
const draft = ref(null);
const quotedLimit = ref(0);
const details = ref({});
const receipt = ref(null);
const search = ref('');
const filter = ref('');
const filters = ref({});
const states = ['AUTHORIZED', 'CLEARED', 'DECLINED', 'REFUNDED', 'REVERSED', 'EXPIRED', 'VERIFIED'];
const used = computed(() => Math.max(0, selected.value.limit_cents - remaining.value));
const spentPercent = computed(() => {
    const percent = used.value / selected.value.limit_cents * 100;
    return percent > 0 && percent < 0.1 ? '<0.1%' : percent.toFixed(1) + '%';
});
const short = computed(() => settings.value.available_cents < quotedFee.value);
const chart = computed(() => {
    const now = new Date();
    const months = details.value.monthly ?? {};
    const max = Math.max(1, ...Object.values(months));
    return Array.from({ length: 12 }, (_, i) => {
        const period = new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth() - 11 + i, 1)).toISOString().slice(0, 7);
        const amount = Number(months[period] || 0);
        return { period, amount, height: Math.max(2, amount / max * 100) + '%' };
    });
});
const day = item => item?.occurred_at ? dateLabel(item.occurred_at, true) : '';
const address = b => b ? [b.name, b.line1, b.line2, b.city, b.state, b.postcode, b.country].filter(Boolean).join(', ') : '';
const statusLabel = item => __t(item.issue ? 'virtual_cards.review' : 'virtual_cards.tx_' + (item.credited_cents > 0 ? 'REFUNDED' : item.status));
const amountLabel = item => !item.currency ? '—' : item.credited_cents > 0 ? '+' + usd(item.credited_cents)
    : (item.debited_cents > 0 ? '−' : '') + usd(item.debited_cents || item.amount_cents);
function applyFilters() {
    filters.value = { search: search.value, status: filter.value };
    dismiss();
    items.value = [];
    page.value = 0;
    loadActivity();
}
const intervals = ['DAILY', 'WEEKLY', 'MONTHLY', 'ALL_TIME'];
const cards = computed(() => settings.value?.cards ?? []);
const selected = computed(() => cards.value.find(card => card.id === selectedId.value));
const quotedFee = ref(0);
const quotedMode = ref(null);
const orderingMessage = computed(() => {
    if (!settings.value?.ordering) return __t('virtual_cards.ordering_closed');
    if (!settings.value.eligible_wallet) return __t('virtual_cards.wallet_ineligible');
    if (cards.value.some(card => card.status === 'processing' && card.provider_mode === settings.value.provider_mode)) return __t('virtual_cards.order_processing');
    if (settings.value.used_slots >= settings.value.max_cards) return __t('virtual_cards.quota');
    if (!settings.value.eligible_member) return __t('virtual_cards.ineligible');
    return '';
});
const canStart = computed(() => settings.value && !orderingMessage.value);
let initialForm;
let editingDialog;
let detailVersion = 0;
let pollTimer;
let activityTimer;
let revealTimer;
let version = 0;
let loadInFlight = false;
let disposed = false;

const api = () => colibriAPI().wallet();
const usd = cents => new Intl.NumberFormat(undefined, { style: 'currency', currency: 'USD', currencyDisplay: 'narrowSymbol' }).format(cents / 100);
const balance = cents => !visible.value ? '••••' : cents == null ? '—' : usd(cents);
const balanceLabel = mode => __t(mode === 'test' ? 'virtual_cards.test_balance' : 'virtual_cards.wallet_available');
const dateLabel = (date, onlyDay = false) => {
    const value = new Date(date.replace(' ', 'T') + (date.includes('T') ? '' : 'Z'));
    return onlyDay ? value.toLocaleDateString() : value.toLocaleString();
};
const cardLabel = card => card.nickname + (card.last_four ? ' · •••• ' + card.last_four : '')
    + (card.provider_mode === 'test' ? ' · ' + __t('virtual_cards.mode_test') : '');
const message = err => err.response?.data?.message || __t('virtual_cards.provider_unavailable');

async function load(silent = false) {
    if (loadInFlight || disposed) return;
    loadInFlight = true;
    if (!silent) error.value = '';
    try {
        const previous = selected.value?.status;
        const { data } = await api().getFrom('virtual-cards');
        if (disposed) return;
        settings.value = data.data;
        if (!silent && settings.value.draft && canStart.value) openCreate();
        if (dialog.value === 'create' && !canStart.value) dialogError.value = orderingMessage.value;
        if (!selected.value) {
            const saved = localStorage.getItem(storageKey);
            selectCard(cards.value.find(card => card.id === saved)?.id ?? cards.value[0]?.id ?? null);
        } else if (previous === 'processing' && selected.value.status !== 'processing') {
            refreshDetails(selectedId.value);
            refreshWallet();
        }
    } catch (err) {
        if (!silent) error.value = message(err);
    } finally {
        loading.value = false;
        loadInFlight = false;
    }
}

async function refreshDetails(id) {
    const current = ++detailVersion;
    if (details.value.id !== id) {
        details.value = {};
        remaining.value = null;
        resetsAt.value = null;
    }
    if (!id) return;
    try {
        const { data } = await api().getFrom('virtual-cards/' + id);
        if (id === selectedId.value && current === detailVersion) {
            details.value = data.data;
            remaining.value = data.data.remaining_cents ?? null;
            resetsAt.value = data.data.resets_at ?? null;
        }
    } catch {
        if (current === detailVersion) {
            remaining.value = null;
            details.value = {};
        }
    }
}

function selectCard(id) {
    selectedId.value = id;
    if (id) localStorage.setItem(storageKey, id);
}

async function loadActivity(next = 1) {
    const id = selectedId.value;
    const query = filters.value;
    if (!id || activityBusy.value) return;
    activityBusy.value = true;
    activityError.value = '';
    try {
        const { data } = await api().params({ page: next, ...filters.value }).getFrom('virtual-cards/' + id + '/activity');
        if (id !== selectedId.value || query !== filters.value) return;
        items.value = next === 1 ? data.data.items : [...items.value, ...data.data.items];
        hasMore.value = data.data.has_more;
        page.value = next;
    } catch (err) {
        if (id === selectedId.value) activityError.value = message(err);
    } finally {
        activityBusy.value = false;
        if (id !== selectedId.value || query !== filters.value) loadActivity();
    }
}

function refreshWallet() {
    return Promise.allSettled([props.walletStore.fetchWalletData({ silent: true }), props.walletStore.fetchTransactions()]);
}

function openDialog(name) {
    dialogError.value = '';
    fields.value = {};
    dialog.value = name;
    if (!route.query.card_dialog) router.push({ query: { ...route.query, card_dialog: '1' } });
}

function openCreate() {
    draft.value = settings.value.draft ?? null;
    quotedFee.value = draft.value?.fee_cents ?? settings.value.fee_cents;
    quotedLimit.value = draft.value?.limit_cents ?? settings.value.max_limit_cents;
    quotedMode.value = draft.value?.provider_mode ?? settings.value.provider_mode;
    form.value = { nickname: draft.value?.nickname ?? '', billing: { country: '', ...draft.value?.billing } };
    openDialog('create');
}

function editBilling() {
    if (form.value.nickname === form.value.billing.name) form.value.nickname = '';
    initialForm = JSON.stringify(form.value);
    openDialog('billing');
}

async function saveBilling() {
    if (busy.value) return;
    const generation = version;
    busy.value = true;
    dialogError.value = '';
    fields.value = {};
    try {
        const { data } = await api().with(form.value).sendTo('virtual-cards/draft');
        if (version !== generation) return;
        settings.value.draft = data.data;
        openCreate();
        load(true);
    } catch (err) {
        if (version !== generation) return;
        fields.value = err.response?.data?.errors ?? {};
        busy.value = false;
        await nextTick();
        if (version !== generation) return;
        const invalid = billingForm.value?.querySelector('[aria-invalid="true"]');
        if (invalid) {
            invalid.focus({ preventScroll: true });
            invalid.scrollIntoView({ block: 'center' });
        } else {
            dialogError.value = Object.values(fields.value).flat()[0] || message(err);
        }
    } finally {
        if (version === generation) busy.value = false;
    }
}

function deposit() {
    dismiss();
    emit('deposit');
}

watch(() => props.walletStore.walletData?.balance?.formatted, async () => {
    await load(true);
    if (selectedId.value) refreshDetails(selectedId.value);
    if (!dialog.value && draft.value && settings.value.draft && !short.value && canStart.value) openCreate();
});
function openLimits() {
    form.value = { limit: selected.value.limit_cents / 100, interval: selected.value.interval };
    initialForm = JSON.stringify(form.value);
    openDialog('limits');
}

function dirty() {
    return !busy.value && ['billing', 'limits'].includes(dialog.value) && JSON.stringify(form.value) !== initialForm;
}

function closeDialog() {
    if (busy.value) return;
    if (dirty()) {
        editingDialog = dialog.value;
        dialog.value = 'discard';
    } else {
        dismiss();
    }
}

function resetDialog() {
    version++;
    clearTimeout(revealTimer);
    revealUrl.value = '';
    password.value = '';
    dialog.value = '';
    busy.value = false;
}

function dismiss() {
    resetDialog();
    const { card_dialog, ...query } = route.query;
    if (card_dialog) router.replace({ query });
}

function allowNavigation() {
    if (dirty() && !window.confirm(__t('virtual_cards.discard_confirm'))) return false;
    resetDialog();
    return true;
}

onBeforeRouteUpdate(to => {
    if (!to.query.card_dialog && dialog.value) return allowNavigation();
});
onBeforeRouteLeave(allowNavigation);

function hideSensitive() {
    if (['reveal', 'address', 'cancel', 'unfreeze'].includes(dialog.value)) dismiss();
}

function visibilityChange() {
    if (document.hidden) hideSensitive();
    else {
        load(true);
        if (page.value <= 1) loadActivity();
    }
}

function frameMessage(event) {
    const frame = document.querySelector('iframe[title="Airwallex secure card details"]');
    if (!revealUrl.value || event.origin !== 'https://airwallex.com' || event.source !== frame?.contentWindow) return;
    if (event.data?.type?.endsWith(':details:resize')) frameHeight.value = Math.max(180, Math.min(560, Number(event.data.height) || 290));
    if (event.data?.type?.endsWith(':details:error')) {
        revealUrl.value = '';
        dialogError.value = __t('virtual_cards.provider_unavailable');
    }
}

async function submitForm() {
    if (busy.value) return;
    const mode = dialog.value;
    const generation = version;
    const payload = mode === 'create' ? { request_id: draft.value.request_id }
        : { limit_cents: Math.round(Number(form.value.limit) * 100), interval: form.value.interval };

    busy.value = true;
    fields.value = {};
    dialogError.value = '';
    try {
        const path = mode === 'create' ? 'virtual-cards' : 'virtual-cards/' + selectedId.value + '/limits';
        const { data } = await api().with(payload).sendTo(path);
        if (disposed) return;
        settings.value.draft = null;
        draft.value = null;
        if (mode === 'create') newCardId.value = data.data.id;
        settings.value.cards = [data.data, ...cards.value.filter(card => card.id !== data.data.id)];
        if (selectedId.value === data.data.id) refreshDetails(data.data.id);
        selectCard(data.data.id);
        if (version === generation) dismiss();
        load(true);
        refreshWallet();
    } catch (err) {
        if (version !== generation) return;
        fields.value = err.response?.data?.errors ?? {};
        dialogError.value = Object.values(fields.value).flat()[0] || message(err);
        if (mode === 'create') {
            if (fields.value.request_id) draft.value = null;
            await load(true);
        }
    } finally {
        if (version === generation) busy.value = false;
    }
}

async function changeStatus(action) {
    if (busy.value) return;
    const generation = version;
    busy.value = true;
    dialogError.value = '';
    try {
        const { data } = await api().with({ action, confirm: action === 'cancel', current_password: password.value }).sendTo('virtual-cards/' + selectedId.value + '/status');
        settings.value.cards = cards.value.map(card => card.id === data.data.id ? data.data : card);
        refreshDetails(data.data.id);
        if (version === generation) dismiss();
    } catch (err) {
        if (version === generation) {
            password.value = '';
            dialogError.value = message(err);
            load(true);
        }
    } finally {
        if (version === generation) busy.value = false;
    }
}

async function reveal() {
    if (busy.value) return;
    const generation = version;
    busy.value = true;
    fields.value = {};
    dialogError.value = '';
    try {
        const { data } = await api().with({ current_password: password.value }).sendTo('virtual-cards/' + selectedId.value + '/reveal');
        if (version !== generation || document.hidden) return;
        const url = new URL(data.data.url);
        if (url.origin !== 'https://airwallex.com' || !url.pathname.startsWith('/issuing/pci/v2/')) throw new Error();
        revealUrl.value = url.href;
        const expiry = Date.parse(data.data.expires_at);
        revealTimer = setTimeout(hideSensitive, Math.max(0, Math.min(60000, (expiry || Date.now() + 60000) - Date.now())));
    } catch (err) {
        if (version !== generation) return;
        fields.value = err.response?.data?.errors ?? {};
        dialogError.value = message(err);
    } finally {
        if (version === generation) {
            password.value = '';
            busy.value = false;
        }
    }
}

async function goToActivity() {
    dismiss();
    await nextTick();
    document.getElementById('card-activity-title')?.focus();
}

watch(selected, card => {
    if (!card || card.id !== newCardId.value || !['processing', 'active'].includes(card.status)) newCardId.value = null;
});

watch(selectedId, id => {
    items.value = [];
    page.value = 0;
    hasMore.value = false;
    refreshDetails(id);
    loadActivity();
});

onMounted(() => {
    if (route.query.card_dialog) dismiss();
    load();
    pollTimer = setInterval(() => {
        if (!document.hidden && cards.value.some(card => card.status === 'processing')) load(true);
    }, 3500);
    activityTimer = setInterval(() => {
        if (!document.hidden && page.value <= 1 && !dialog.value) {
            loadActivity();
            refreshDetails(selectedId.value);
        }
    }, 20000);
    document.addEventListener('visibilitychange', visibilityChange);
    window.addEventListener('pagehide', hideSensitive);
    window.addEventListener('message', frameMessage);
});
onUnmounted(() => {
    disposed = true;
    resetDialog();
    clearInterval(pollTimer);
    clearInterval(activityTimer);
    document.removeEventListener('visibilitychange', visibilityChange);
    window.removeEventListener('pagehide', hideSensitive);
    window.removeEventListener('message', frameMessage);
});
</script>

<style scoped>
section[aria-labelledby="virtual-cards-title"] { container-type: inline-size; }
.apply-card { min-height: 3.25rem; border-radius: 999px; font-size: 1rem; font-weight: 600; }
.apply-card:enabled { background: var(--color-lab-pr); color: var(--color-bg-pr); }
.apply-card:disabled { opacity: 1; color: var(--color-lab-sc); }
.cards-layout, .dashboard { display: grid; gap: 1rem; grid-template-columns: minmax(0, 1fr); align-items: start; }
.chart { display: none; }
@container (min-width: 40rem) {
    .dashboard { grid-template-columns: minmax(0, 1fr) minmax(0, 1.1fr); }
    .chart { display: block; }
}
progress { appearance: none; border: 0; border-radius: 8px; overflow: hidden; background: #8b8ba52b; }
progress::-webkit-progress-bar { background: transparent; }
progress::-webkit-progress-value { background: #7066e5; border-radius: 8px; }
.card-field { display: block; width: 100%; min-height: 44px; margin-top: 0.25rem; border-radius: 0.5rem; padding: 0.45rem 0.6rem; }
.field-error { display: block; margin-top: 0.25rem; font-size: 0.875rem; }
.cancel-card :deep(.text-lab-pr) { color: light-dark(#ad252d, #ffa4a4); }
</style>
