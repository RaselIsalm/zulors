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
        <div v-else-if="!selected" class="space-y-4 rounded-xl border border-bord-pr bg-bg-pr p-4">
            <div class="card-art max-w-sm" aria-hidden="true">
                <div class="card-top"><span>VIRTUAL</span><span class="card-brand"><img :src="logo" alt="">Zulors</span></div>
                <div class="card-bottom"><span>•••• &nbsp; ————</span></div>
            </div>
            <p class="text-par-m text-lab-pr">{{ $t('virtual_cards.empty') }}</p>
            <p class="text-par-s text-lab-sc">{{ orderingMessage || $t('virtual_cards.order_fee', { amount: usd(settings.fee_cents) }) }}</p>
            <WalletButton v-if="canStart" :label="$t('virtual_cards.create')" @click="openCreate" />
        </div>
        <div v-else class="cards-layout">
            <nav v-if="cards.length > 1" class="cards-picker min-w-0" :aria-label="$t('virtual_cards.choose')">
                <label class="cards-select block text-par-s text-lab-sc">
                    {{ $t('virtual_cards.choose') }}
                    <select :value="selectedId" class="card-field border border-bord-pr bg-fill-fv text-lab-pr" @change="selectCard($event.target.value)">
                        <option v-for="card in cards" :key="card.id" :value="card.id">{{ cardLabel(card) }}</option>
                    </select>
                </label>
                <ul class="cards-sidebar space-y-1">
                    <li v-for="card in cards" :key="card.id">
                        <button type="button" class="w-full wrap-anywhere rounded-lg border border-bord-pr px-3 py-2 text-left text-par-s"
                            :class="{ 'bg-fill-qt': card.id === selectedId }" :aria-pressed="card.id === selectedId" @click="selectCard(card.id)">{{ cardLabel(card) }}</button>
                    </li>
                </ul>
            </nav>
            <div class="min-w-0 space-y-4">
                <div class="space-y-4 rounded-xl border border-bord-pr bg-bg-pr p-4">
                    <div class="card-art max-w-sm" :aria-label="cardLabel(selected)">
                        <div class="card-top"><span>VIRTUAL</span><span class="card-brand"><img :src="logo" alt="">Zulors</span></div>
                        <div class="card-bottom">
                            <div class="min-w-0"><div v-if="selected.name_on_card" class="wrap-anywhere">{{ selected.name_on_card }}</div>
                                <div>•••• &nbsp; {{ selected.last_four || '————' }}</div></div>
                            <span v-if="selected.brand">{{ selected.brand.toUpperCase() }}</span>
                        </div>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <WalletButton :label="$t('virtual_cards.view_details')" :disabled="selected.status !== 'active'" @click="openDialog('reveal')" />
                        <WalletButton :label="$t('virtual_cards.more')" @click="openDialog('more')" />
                    </div>
                    <div class="space-y-1">
                        <p class="wrap-anywhere text-par-m font-medium text-lab-pr">{{ selected.nickname }}</p>
                        <p class="text-par-s text-lab-sc" role="status">{{ $t('virtual_cards.status_' + selected.status) }} · {{ $t('virtual_cards.purpose_' + selected.purpose) }}<template v-if="selected.provider_mode === 'test'"> · {{ $t('virtual_cards.mode_test') }}</template></p>
                        <p v-if="selected.message" class="text-par-s text-lab-sc">{{ selected.message }}</p>
                    </div>
                    <dl class="grid grid-cols-2 gap-3 border-t border-bord-pr pt-3 text-par-s">
                        <div><dt class="text-lab-sc">{{ $t('virtual_cards.remaining') }}</dt><dd>{{ remaining === null ? '—' : usd(remaining) }}</dd></div>
                        <div><dt class="text-lab-sc">{{ $t('virtual_cards.spending_limit') }}</dt><dd>{{ usd(selected.limit_cents) }}</dd></div>
                        <div><dt class="text-lab-sc">{{ $t('virtual_cards.spent_against_limit') }}</dt><dd>{{ remaining === null ? '—' : usd(Math.max(0, selected.limit_cents - remaining)) }}</dd></div>
                        <div><dt class="text-lab-sc">{{ $t('virtual_cards.limit_interval') }}</dt>
                            <dd>{{ $t('virtual_cards.interval_' + selected.interval) }}</dd>
                            <dd v-if="resetsAt" class="text-lab-sc">{{ $t('virtual_cards.resets', { time: dateLabel(resetsAt) }) }}</dd>
                        </div>
                        <div><dt class="text-lab-sc">{{ $t('virtual_cards.wallet_available') }}</dt><dd>{{ usd(settings.available_cents) }}</dd></div>
                    </dl>
                </div>
                <section id="card-activity" class="space-y-2 rounded-xl border border-bord-pr bg-bg-pr p-4" aria-labelledby="card-activity-title">
                    <h3 id="card-activity-title" tabindex="-1" class="text-par-m font-medium">{{ $t('virtual_cards.activity') }}</h3>
                    <p v-if="activityError" role="alert" class="text-par-s text-lab-sc">{{ activityError }}</p>
                    <p v-else-if="!items.length" class="text-par-s text-lab-sc">{{ activityBusy ? $t('labels.loading') : $t('virtual_cards.no_activity') }}</p>
                    <ul v-else class="divide-y divide-bord-pr">
                        <li v-for="item in items" :key="item.id" class="flex items-center justify-between gap-3 py-2 text-par-s">
                            <div class="min-w-0">
                                <p class="wrap-anywhere text-lab-pr">{{ item.merchant || $t('virtual_cards.activity') }}</p>
                                <p class="text-lab-sc">{{ item.occurred_at ? dateLabel(item.occurred_at) : '—' }}</p>
                            </div>
                            <div class="text-right">
                                <p>{{ item.currency ? (item.credited_cents > 0 ? '+' : '') + usd(item.amount_cents) : '—' }}</p>
                                <p class="text-lab-sc">{{ $t(item.credited_cents > 0 ? 'virtual_cards.tx_REFUNDED' : 'virtual_cards.tx_' + item.status) }}</p>
                            </div>
                        </li>
                    </ul>
                    <WalletButton v-if="hasMore || activityError" :label="$t(activityError ? 'wallet.try_again' : 'virtual_cards.load_more')"
                        :busy="activityBusy" @click="loadActivity(page + 1)" />
                </section>
            </div>
        </div>
    </section>

    <WalletDialog v-if="dialog" :title="$t('virtual_cards.dialog_' + dialog)" icon="credit-card-up"
        :bottom-sheet="dialog === 'more'" @close="closeDialog">
        <p v-if="dialogError" role="alert" class="mb-3 text-par-s text-lab-pr">{{ dialogError }}</p>

        <form v-if="dialog === 'create' || dialog === 'limits'" id="virtual-card-form" class="space-y-3" @submit.prevent="submitForm">
            <fieldset :disabled="busy" class="space-y-3">
                <template v-if="dialog === 'create'">
                    <label class="block">{{ $t('virtual_cards.nickname') }}
                        <input v-model.trim="form.nickname" class="card-field border border-bord-pr bg-fill-fv text-lab-pr" required maxlength="50">
                        <span v-if="fields.nickname" class="field-error">{{ fields.nickname[0] }}</span>
                    </label>
                    <label class="block">{{ $t('virtual_cards.purpose') }}
                        <select v-model="form.purpose" class="card-field border border-bord-pr bg-fill-fv text-lab-pr">
                            <option v-for="purpose in purposes" :key="purpose" :value="purpose">{{ $t('virtual_cards.purpose_' + purpose) }}</option>
                        </select>
                    </label>
                    <div v-if="settings.needs_holder" class="space-y-2 rounded-lg border border-bord-pr p-3">
                        <p class="text-par-s text-lab-sc">{{ $t('virtual_cards.holder_info') }}</p>
                        <label v-for="key in holderFields" :key="key" class="block text-par-s">
                            {{ $t('virtual_cards.holder_' + key) }}
                            <input v-model.trim="form.holder[key]" class="card-field border border-bord-pr bg-fill-fv text-lab-pr" :type="key === 'date_of_birth' ? 'date' : 'text'"
                                :required="key !== 'state'" :maxlength="key === 'country' ? 2 : 100">
                            <span v-if="fields['holder.' + key]" class="field-error">{{ fields['holder.' + key][0] }}</span>
                        </label>
                        <label class="flex items-start gap-2 text-par-s">
                            <input v-model="form.holder.consent" type="checkbox" required class="mt-1">
                            <span>{{ $t('virtual_cards.holder_consent') }}</span>
                        </label>
                        <span v-if="fields['holder.consent']" class="field-error">{{ fields['holder.consent'][0] }}</span>
                    </div>
                </template>
                <label class="block">{{ $t('virtual_cards.limit_usd') }}
                    <input v-model="form.limit" type="number" min="0.01" :max="settings.max_limit_cents / 100" step="0.01" required class="card-field border border-bord-pr bg-fill-fv text-lab-pr">
                    <span v-if="fields.limit_cents" class="field-error">{{ fields.limit_cents[0] }}</span>
                </label>
                <label class="block">{{ $t('virtual_cards.limit_interval') }}
                    <select v-model="form.interval" class="card-field border border-bord-pr bg-fill-fv text-lab-pr">
                        <option v-for="interval in intervals" :key="interval" :value="interval">{{ $t('virtual_cards.interval_' + interval) }}</option>
                    </select>
                </label>
                <div v-if="dialog === 'create'" class="space-y-1 text-par-s text-lab-sc">
                    <p>{{ $t('virtual_cards.order_fee', { amount: usd(quotedFee) }) }}</p>
                    <p v-if="quotedMode !== 'test'">{{ $t('virtual_cards.after_fee', { amount: usd(Math.max(0, settings.available_cents - quotedFee)) }) }}</p>
                    <p v-else>{{ $t('virtual_cards.test_fee_note') }}</p>
                    <p v-if="fields.fee_cents" class="field-error">{{ fields.fee_cents[0] }}</p>
                </div>
            </fieldset>
        </form>

        <div v-else-if="dialog === 'more'" class="divide-y divide-bord-pr">
            <WalletRow v-if="['active', 'inactive'].includes(selected?.status)" actionable icon="lock-01"
                :label="$t(selected.status === 'active' ? 'virtual_cards.freeze' : 'virtual_cards.unfreeze')" @click="changeStatus(selected.status === 'active' ? 'freeze' : 'unfreeze')" />
            <WalletRow v-if="['active', 'inactive'].includes(selected?.status)" actionable icon="settings-01" :label="$t('virtual_cards.spending_limit')" @click="openLimits" />
            <WalletRow actionable icon="receipt" :label="$t('virtual_cards.activity')" @click="goToActivity" />
            <WalletRow v-if="['active', 'inactive', 'blocked', 'lost', 'stolen'].includes(selected?.status)" actionable icon="x"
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

        <p v-else-if="dialog === 'cancel'" class="text-par-m text-lab-pr">{{ $t('virtual_cards.cancel_confirm', { digits: selected?.last_four ?? '—' }) }}</p>
        <p v-else-if="dialog === 'discard'" class="text-par-m text-lab-pr">{{ $t('virtual_cards.discard_confirm') }}</p>

        <template #footer>
            <template v-if="dialog === 'discard'">
                <WalletButton :label="$t('virtual_cards.keep_editing')" @click="dialog = editingDialog" />
                <WalletButton :label="$t('virtual_cards.discard')" @click="dismiss()" />
            </template>
            <template v-else>
                <WalletButton secondary :label="$t(dialog === 'cancel' ? 'virtual_cards.back' : 'labels.close')" @click="closeDialog()" />
                <WalletButton v-if="dialog === 'create' || dialog === 'limits'" type="submit" form="virtual-card-form"
                    :label="$t(dialog === 'create' ? 'virtual_cards.create' : 'virtual_cards.save')" :busy="busy" />
                <WalletButton v-if="dialog === 'reveal' && !revealUrl" type="submit" form="virtual-card-reveal"
                    :label="$t('virtual_cards.view_details')" :busy="busy" />
                <WalletButton v-if="dialog === 'cancel'" :label="$t('virtual_cards.cancel')" :busy="busy" @click="changeStatus('cancel')" />
            </template>
        </template>
    </WalletDialog>
</template>

<script setup>
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { onBeforeRouteLeave, onBeforeRouteUpdate, useRoute, useRouter } from 'vue-router';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
import WalletButton from './WalletButton.vue';
import WalletDialog from './WalletDialog.vue';
import WalletRow from './WalletRow.vue';

const props = defineProps({ walletStore: Object });
const emit = defineEmits(['close']);
const route = useRoute();
const router = useRouter();
const logo = embedder('assets.logos.url');
const settings = ref(null);
const selectedId = ref(null);
const loading = ref(true);
const error = ref('');
const dialog = ref('');
const dialogError = ref('');
const fields = ref({});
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
const holderFields = ['first_name', 'last_name', 'date_of_birth', 'country', 'city', 'line1', 'postcode', 'state'];
const purposes = ['shopping', 'subscriptions', 'business', 'other'];
const intervals = ['DAILY', 'WEEKLY', 'MONTHLY', 'ALL_TIME'];
const cards = computed(() => settings.value?.cards ?? []);
const selected = computed(() => cards.value.find(card => card.id === selectedId.value));
const quotedFee = ref(0);
const quotedMode = ref(null);
const orderingMessage = computed(() => {
    if (!settings.value?.ordering) return __t('virtual_cards.ordering_off');
    if (!settings.value.eligible_wallet) return __t('virtual_cards.wallet_ineligible');
    if (cards.value.some(card => card.status === 'processing' && card.provider_mode === settings.value.provider_mode)) return __t('virtual_cards.order_processing');
    if (settings.value.used_slots >= settings.value.max_cards) return __t('virtual_cards.quota');
    if (settings.value.provider_mode !== 'test' && settings.value.available_cents < settings.value.fee_cents) return __t('virtual_cards.balance_low');
    return '';
});
const canStart = computed(() => settings.value && !orderingMessage.value);
let initialForm;
let editingDialog;
let requestId;
let pollTimer;
let activityTimer;
let revealTimer;
let version = 0;
let loadInFlight = false;
let disposed = false;

const api = () => colibriAPI().wallet();
const usd = cents => new Intl.NumberFormat(undefined, { style: 'currency', currency: 'USD', currencyDisplay: 'code' }).format(cents / 100);
const dateLabel = date => new Date(date.replace(' ', 'T') + (date.includes('T') ? '' : 'Z')).toLocaleString();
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
    remaining.value = null;
    resetsAt.value = null;
    if (!id) return;
    try {
        const { data } = await api().getFrom('virtual-cards/' + id);
        if (id === selectedId.value) {
            remaining.value = data.data.remaining_cents ?? null;
            resetsAt.value = data.data.resets_at ?? null;
        }
    } catch {
        // The last confirmed spending limit remains available in the card list.
    }
}

function selectCard(id) {
    selectedId.value = id;
    if (id) localStorage.setItem(storageKey, id);
}

async function loadActivity(next = 1) {
    const id = selectedId.value;
    if (!id || activityBusy.value) return;
    activityBusy.value = true;
    activityError.value = '';
    try {
        const { data } = await api().params({ page: next }).getFrom('virtual-cards/' + id + '/activity');
        if (id !== selectedId.value) return;
        items.value = next === 1 ? data.data.items : [...items.value, ...data.data.items];
        hasMore.value = data.data.has_more;
        page.value = next;
    } catch (err) {
        if (id === selectedId.value) activityError.value = message(err);
    } finally {
        activityBusy.value = false;
        if (id !== selectedId.value) loadActivity();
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
    quotedFee.value = settings.value.fee_cents;
    quotedMode.value = settings.value.provider_mode;
    requestId = crypto.randomUUID();
    form.value = { nickname: '', purpose: 'shopping', limit: Math.min(1000, settings.value.max_limit_cents) / 100,
        interval: 'MONTHLY', holder: Object.fromEntries(holderFields.map(key => [key, ''])) };
    form.value.holder.consent = false;
    initialForm = JSON.stringify(form.value);
    openDialog('create');
}

function openLimits() {
    form.value = { limit: selected.value.limit_cents / 100, interval: selected.value.interval };
    initialForm = JSON.stringify(form.value);
    openDialog('limits');
}

function dirty() {
    return !busy.value && ['create', 'limits'].includes(dialog.value) && JSON.stringify(form.value) !== initialForm;
}

function closeDialog() {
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
    if (dialog.value === 'reveal') dismiss();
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
    const limit = { limit_cents: Math.round(Number(form.value.limit) * 100), interval: form.value.interval };
    const payload = mode === 'create'
        ? { ...limit, request_id: requestId, provider_mode: quotedMode.value, nickname: form.value.nickname, purpose: form.value.purpose, fee_cents: quotedFee.value }
        : limit;
    if (mode === 'create' && settings.value.needs_holder) {
        payload.holder = { ...form.value.holder, country: form.value.holder.country.toUpperCase() };
    }

    busy.value = true;
    fields.value = {};
    dialogError.value = '';
    try {
        const path = mode === 'create' ? 'virtual-cards' : 'virtual-cards/' + selectedId.value + '/limits';
        const { data } = await api().with(payload).sendTo(path);
        if (disposed) return;
        settings.value.cards = [data.data, ...cards.value.filter(card => card.id !== data.data.id)];
        selectCard(data.data.id);
        refreshDetails(data.data.id);
        if (version === generation) dismiss();
        load(true);
        refreshWallet();
    } catch (err) {
        if (version !== generation) return;
        fields.value = err.response?.data?.errors ?? {};
        dialogError.value = Object.values(fields.value).flat()[0] || message(err);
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
        const { data } = await api().with({ action, confirm: action === 'cancel' }).sendTo('virtual-cards/' + selectedId.value + '/status');
        settings.value.cards = cards.value.map(card => card.id === data.data.id ? data.data : card);
        refreshDetails(data.data.id);
        if (version === generation) dismiss();
    } catch (err) {
        if (version === generation) dialogError.value = message(err);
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
        if (!document.hidden && page.value <= 1) loadActivity();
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
.cards-layout { display: grid; gap: 1rem; }
.cards-sidebar { display: none; }
@media (min-width: 1024px) {
    .cards-layout:has(.cards-picker) { grid-template-columns: minmax(8rem, 0.8fr) minmax(0, 2fr); }
    .cards-sidebar { display: block; }
    .cards-select { display: none; }
}
.card-art {
    aspect-ratio: 1.586;
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    gap: 0.75rem;
    border-radius: 1rem;
    padding: clamp(0.8rem, 3vw, 1.35rem);
    color: #fff;
    background: radial-gradient(ellipse at 95% 10%, #4e46aa, transparent 65%), linear-gradient(145deg, #151738, #211e59);
    box-shadow: inset 0 0 0 1px #ffffff20;
}
.card-top, .card-bottom { display: flex; align-items: center; justify-content: space-between; gap: 0.6rem; }
.card-top { font-size: 0.7rem; letter-spacing: 0.14em; }
.card-brand { display: inline-flex; align-items: center; font-size: 0.95rem; font-weight: 600; letter-spacing: normal; gap: 0.4rem; }
.card-brand img { width: 1.5rem; height: 1.5rem; object-fit: contain; }
.card-bottom { font-size: 0.8rem; line-height: 1.45; align-items: end; }
.card-field { display: block; width: 100%; min-height: 44px; margin-top: 0.25rem; border-radius: 0.5rem; padding: 0.45rem 0.6rem; }
.field-error { display: block; margin-top: 0.25rem; font-size: 0.875rem; }
.cancel-card :deep(.text-lab-pr) { color: light-dark(#ad252d, #ffa4a4); }
</style>
