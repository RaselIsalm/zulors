<template>
    <WalletDialog :title="$t('wallet.transaction_details')" icon="receipt" @close="$emit('close')">
        <div class="rounded-xl border border-bord-pr px-3 py-2.5">
            <p class="wrap-anywhere text-par-m font-medium text-lab-pr">{{ transaction.nowpayments ? $t('wallet.crypto') : transaction.source?.name || transaction.type?.label }}</p>
            <p v-if="transaction.source?.name" class="text-par-s text-lab-sc">{{ transaction.type?.label }}</p>
            <p class="mt-1 wrap-anywhere text-xl font-semibold tabular-nums text-lab-pr">
                {{ transaction.nowpayments && transaction.id < 0 ? '' : transaction.is_incoming ? '+' : '−' }}{{ transaction.amount.formatted }}
            </p>
        </div>
        <div class="mt-2 divide-y divide-bord-pr">
            <WalletRow v-if="transaction.binance_order_id" icon="receipt"
                :label="$t('wallet.binance_order_reference')" :description="transaction.binance_order_id">
                <template #end><WalletCopy :value="transaction.binance_order_id" :label="$t('wallet.copy_transaction_reference')" /></template>
            </WalletRow>
            <WalletRow v-for="row in rows" :key="row.label" :icon="row.icon" :label="$t(row.label)" :description="row.value || '—'">
                <template v-if="row.copy && row.value" #end>
                    <WalletCopy :value="row.value" :label="$t('wallet.copy_transaction_reference')" />
                </template>
            </WalletRow>
            <p v-if="transaction.nowpayments?.review" role="status" class="py-3 text-par-s text-lab-pr">{{ transaction.nowpayments.review }}</p>
            <p v-else-if="transaction.nowpayments && transaction.status?.key === 'pending'" role="status" class="py-3 text-par-s text-lab-sc">{{ $t('wallet.crypto_pending') }}</p>
            <WalletRow v-if="transaction.message" icon="message-square-02" :label="$t('labels.message')" :description="transaction.message" />
        </div>
        <div class="border-t border-bord-pr pt-3 text-par-s leading-relaxed text-lab-sc">
            <p>{{ $t('wallet.transaction_helper_text') }}</p>
            <p v-html="$t('wallet.support_team_email', { email: $embedder('contacts.support_email') })"></p>
            <a class="text-brand-900 hover:underline" :href="$getRoute('help_center')" target="_blank" rel="noopener noreferrer">{{ $t('labels.help_center') }}</a>
        </div>
    </WalletDialog>
</template>

<script setup>
import { computed } from 'vue';
import WalletCopy from './WalletCopy.vue';
import WalletDialog from './WalletDialog.vue';
import WalletRow from './WalletRow.vue';

const props = defineProps({ transaction: { type: Object, required: true } });
defineEmits(['close']);
const rows = computed(() => {
    const transaction = props.transaction;
    const receipt = transaction.nowpayments;
    const difference = receipt?.difference;
    const comparable = receipt?.currency && (!receipt.actually_paid_currency || receipt.actually_paid_currency === receipt.currency);
    const showDifference = comparable && typeof difference === 'string' && /[1-9]/.test(difference);
    const crypto = receipt ? [
        ['wallet.gateway_charge', 'USD ' + receipt.charge_usd],
        ['wallet.crypto_total', 'USD ' + receipt.total_usd],
        ['wallet.wallet_credit', 'USD ' + receipt.credited_usd],
        ['wallet.provider_id', receipt.payment_id, true],
        ['wallet.crypto_network', receipt.network],
        ['wallet.crypto_expected', receipt.pay_amount && [receipt.pay_amount, receipt.currency].join(' ')],
        ['wallet.crypto_paid', receipt.actually_paid && [receipt.actually_paid, receipt.actually_paid_currency || receipt.currency].join(' ')],
        [difference?.startsWith('-') ? 'wallet.crypto_shortfall' : 'wallet.crypto_excess',
            showDifference && [difference.replace(/^-/, ''), receipt.currency].join(' ')],
        ['wallet.crypto_txid', receipt.txid, true],
    ].filter(([, value]) => value).map(([label, value, copy]) => ({ icon: 'receipt', label, value, copy })) : [];
    return [
        { icon: 'calendar-check-01', label: 'wallet.transaction_date', value: transaction.date?.formatted },
        { icon: 'info-circle', label: 'wallet.transaction_status', value: transaction.status?.label },
        ...(transaction.card_reference ? [{ icon: 'credit-card-up', label: 'virtual_cards.reference', value: transaction.card_reference, copy: true }] : []),
        ...(receipt ? crypto : [{ icon: 'receipt', label: 'wallet.commission', value: transaction.commission?.amount?.formatted }]),
        { icon: 'copy-06', label: 'wallet.transaction_tnxid', value: transaction.tnx_id, copy: true },
        { icon: 'coins-stacked-01', label: 'wallet.transaction_currency', value: transaction.currency?.name },
        ...(receipt ? [] : [{ icon: 'wallet-02', label: 'wallet.transaction_total', value: transaction.total?.formatted }]),
    ];
});
</script>
