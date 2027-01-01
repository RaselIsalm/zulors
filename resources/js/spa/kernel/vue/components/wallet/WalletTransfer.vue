<template>
    <WalletDialog :title="$t('wallet.transfer_money')" icon="send-01" :busy="submitting" @close="$emit('close')">
        <form :id="formId" @submit.prevent="submit">
            <fieldset :disabled="submitting" class="min-w-0 space-y-4">
                <template v-if="step === 'receiver'">
                    <WalletField v-model="query" icon="user-01" :label="$t('wallet.receiver')"
                        :placeholder="$t('wallet.receiver_placeholder')" :errors="errors.wallet_number">
                        {{ $t('wallet.receiver_helper') }}
                    </WalletField>
                    <div>
                        <p v-if="loadingHistory || searching" class="text-par-s text-lab-sc" role="status">{{ $t('labels.loading') }}</p>
                        <p v-else-if="!receivers.length" class="text-par-s text-lab-sc">{{ $t('empty_state.no_results') }}</p>
                        <p v-else-if="!query.trim()" class="mb-1 text-par-s text-lab-sc">{{ $t('chat.search_recent') }}</p>
                        <div v-if="receivers.length" class="divide-y divide-bord-pr overflow-hidden rounded-xl border border-bord-pr">
                            <WalletRow v-for="receiver in receivers" :key="receiver.wallet_number" actionable icon="user-01"
                                :label="receiver.relations.user.name" :description="receiver.wallet_number"
                                @click="chooseReceiver(receiver)">
                                <template v-if="receiver.relations.user.avatar_url" #icon>
                                    <img :src="receiver.relations.user.avatar_url" alt="" class="size-9 rounded-lg object-cover">
                                </template>
                            </WalletRow>
                        </div>
                    </div>
                </template>
                <template v-else>
                    <div ref="recipientSummary" tabindex="-1" class="rounded-xl border border-bord-pr">
                        <WalletRow icon="user-01" :label="receiver.relations.user.name" :description="receiver.wallet_number">
                            <template #end>
                                <WalletButton secondary :label="$t('wallet.change_receiver')" @click="changeReceiver" />
                            </template>
                        </WalletRow>
                    </div>
                    <WalletField v-model="amount" decimal icon="coins-stacked-01" :label="$t('wallet.transfer_amount')"
                        :placeholder="formatAmount(0)" :errors="errors.amount">
                        <span class="block">{{ $t('wallet.transfer_amount_limits', { min_amount: minAmount, max_amount: maxAmount }) }}</span>
                        <span class="block">{{ $t('wallet.available_to_transfer', { amount: availableLabel }) }}</span>
                    </WalletField>
                    <WalletField v-model="message" multiline icon="message-square-02" :label="$t('wallet.transfer_message')" :errors="errors.message">
                        <span :class="message.length > 140 && 'text-red-900'">{{ message.length }}/140</span>
                    </WalletField>
                    <dl class="space-y-1 rounded-lg bg-fill-fv p-3 text-par-s text-lab-sc">
                        <div class="flex flex-wrap items-baseline justify-between gap-x-3">
                            <dt>{{ $t('wallet.transfer_amount') }}</dt><dd class="tabular-nums text-lab-pr">{{ formatAmount(displayAmount) }}</dd>
                        </div>
                        <div class="flex flex-wrap items-baseline justify-between gap-x-3">
                            <dt>{{ $t('wallet.commission') }}</dt><dd class="tabular-nums text-lab-pr">{{ formatAmount(commission) }}</dd>
                        </div>
                        <div class="flex flex-wrap items-baseline justify-between gap-x-3 border-t border-bord-pr pt-1">
                            <dt>{{ $t('wallet.recipient_receives') }}</dt><dd class="tabular-nums text-lab-pr">{{ formatAmount(Math.max(displayAmount - commission, 0)) }}</dd>
                        </div>
                    </dl>
                </template>
                <p class="text-par-s leading-relaxed text-lab-sc" v-html="$t('wallet.tos_agree', { tos_link: $getRoute('terms_of_use') })"></p>
            </fieldset>
        </form>
        <template #footer>
            <WalletButton secondary :label="$t('labels.cancel')" :disabled="submitting" @click="$emit('close')" />
            <WalletButton type="submit" :form="formId" icon="send-01"
                :label="$t(step === 'receiver' ? 'labels.continue' : 'wallet.make_transfer')"
                :busy="submitting" :disabled="step === 'receiver' ? !exactReceiver : !valid" />
        </template>
    </WalletDialog>
</template>

<script setup>
import { computed, nextTick, onMounted, reactive, ref, useId, watch } from 'vue';
import WalletButton from './WalletButton.vue';
import WalletDialog from './WalletDialog.vue';
import WalletField from './WalletField.vue';
import WalletRow from './WalletRow.vue';

const props = defineProps({ walletStore: { type: Object, required: true } });
const emit = defineEmits(['close']);
const formId = useId();
const recipientSummary = ref(null);
const step = ref('receiver');
const receiver = ref(null);
const query = ref('');
const amount = ref('');
const message = ref('');
const loadingHistory = ref(true);
const searching = ref(false);
const submitting = ref(false);
const remoteReceiver = ref(null);
const errors = reactive({ wallet_number: [], amount: [], message: [] });

const queryKey = computed(() => query.value.trim().toLowerCase());
const history = computed(() => props.walletStore.receiverHistory ?? []);
const receivers = computed(() => {
    const key = queryKey.value;
    if (!key) return history.value.slice(0, 5);
    const matches = history.value.filter(item => item.wallet_number.toLowerCase().includes(key)
        || item.relations.user.name.toLowerCase().includes(key));
    if (remoteReceiver.value?.wallet_number) matches.unshift(remoteReceiver.value);
    return [...new Map(matches.map(item => [item.wallet_number, item])).values()].slice(0, 8);
});
const exactReceiver = computed(() => receivers.value.find(item => item.wallet_number.toLowerCase() === queryKey.value));
const walletData = computed(() => props.walletStore.walletData);
const currency = computed(() => walletData.value?.currency?.symbol || '');
const available = computed(() => walletData.value?.transferable_balance || walletData.value?.cash_balance);
const availableLabel = computed(() => available.value?.formatted || formatAmount(0));
const minAmount = Number(embedder('config.wallet.transfer.min_amount', 0));
const maxAmount = Number(embedder('config.wallet.transfer.max_amount', 1000000));
const amountValue = computed(() => Number(amount.value));
const displayAmount = computed(() => Number.isFinite(amountValue.value) ? Math.max(0, amountValue.value) : 0);
const rate = Number(config('wallet.transfer.commission') || 0);
const commission = computed(() => displayAmount.value * rate / 100);
const valid = computed(() => receiver.value && Number.isFinite(amountValue.value)
    && amountValue.value >= minAmount && amountValue.value <= maxAmount
    && amountValue.value <= Number(available.value?.raw || 0) && message.value.length <= 140);

function formatAmount(value) {
    return `${value.toFixed(2)} ${currency.value}`.trim();
}

onMounted(async () => {
    try {
        await props.walletStore.fetchReceiverHistory();
    } finally {
        loadingHistory.value = false;
    }
});

watch(query, (value, previousValue, onCleanup) => {
    errors.wallet_number = [];
    remoteReceiver.value = null;
    searching.value = false;
    const key = value.trim();
    if (key.length < 3 || exactReceiver.value) return;
    let current = true;
    searching.value = true;
    const timer = setTimeout(async () => {
        try {
            const response = await props.walletStore.fetchReceivers(key);
            if (current) remoteReceiver.value = response.data.data;
        } catch {
            if (current) remoteReceiver.value = null;
        } finally {
            if (current) searching.value = false;
        }
    }, 300);
    onCleanup(() => {
        current = false;
        clearTimeout(timer);
    });
});
watch(amount, () => { errors.amount = []; });
watch(message, () => { errors.message = []; });

async function chooseReceiver(item) {
    receiver.value = item;
    step.value = 'amount';
    await nextTick();
    recipientSummary.value?.focus({ preventScroll: true });
}

async function changeReceiver() {
    step.value = 'receiver';
    await nextTick();
    document.getElementById(formId)?.querySelector('input')?.focus({ preventScroll: true });
}

async function submit() {
    if (submitting.value) return;
    if (step.value === 'receiver') {
        if (exactReceiver.value) chooseReceiver(exactReceiver.value);
        return;
    }
    if (!valid.value) return;
    submitting.value = true;
    Object.assign(errors, { wallet_number: [], amount: [], message: [] });
    try {
        const result = await props.walletStore.makeTransfer({ amount: amount.value, wallet_number: receiver.value.wallet_number, message: message.value });
        toastSuccess(result?.data?.data?.status === 'pending' ? __t('virtual_cards.debit_pending') : __t('toast.wallet.transfer.success'));
        await Promise.allSettled([props.walletStore.fetchWalletData(), props.walletStore.fetchTransactions(), props.walletStore.fetchReceiverHistory(true)]);
        emit('close');
    } catch (error) {
        const response = error.response?.data;
        for (const field of Object.keys(errors)) errors[field] = response?.errors?.[field] ?? [];
        if (errors.wallet_number.length) await changeReceiver();
        if (response?.message) toastError(response.message);
    } finally {
        submitting.value = false;
    }
}
</script>
