<template>
    <WalletRow actionable aria-haspopup="dialog" :icon="icon" :icon-type="deposit ? 'line' : 'solid'"
        :label="transaction.nowpayments ? $t('wallet.crypto') : transaction.source?.name || transaction.type?.label || transaction.amount.formatted" @click="$emit('select', transaction)">
        <template #description>
            {{ [transaction.type?.label, transaction.status?.label].filter(Boolean).join(' · ') }}
        </template>
        <template #end>
            <span class="min-w-0 max-w-[42%] text-right">
                <span class="block wrap-anywhere text-par-m font-medium tabular-nums" :class="!unposted && transaction.is_incoming ? 'text-green-700' : 'text-lab-pr'">
                    {{ unposted ? '' : transaction.is_incoming ? '+' : '−' }}{{ transaction.amount.formatted }}
                </span>
                <span class="block text-par-s text-lab-sc">{{ transaction.date?.time_ago }}</span>
            </span>
            <SvgIcon name="chevron-right" classes="size-4 shrink-0 text-lab-sc" aria-hidden="true" />
        </template>
    </WalletRow>
</template>

<script setup>
import { computed } from 'vue';
import SvgIcon from '@/kernel/vue/components/icons/SvgIcon.vue';
import WalletRow from './WalletRow.vue';

const props = defineProps({ transaction: { type: Object, required: true } });
defineEmits(['select']);
const unposted = computed(() => props.transaction.nowpayments && props.transaction.id < 0);
const deposit = computed(() => props.transaction.type?.key === 'deposit');
const icon = computed(() => deposit.value ? 'credit-card-up'
    : props.transaction.is_incoming ? 'arrow-narrow-down-left' : 'arrow-narrow-up-right');
</script>
