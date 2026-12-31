<template>
    <section class="overflow-hidden rounded-xl border border-bord-pr bg-bg-pr">
        <div class="flex items-center justify-between gap-3 px-3 py-2.5">
            <div class="min-w-0">
                <p class="text-par-s text-lab-sc">{{ $t('wallet.current_balance') }}</p>
                <p class="mt-1 wrap-anywhere text-3xl font-semibold tabular-nums text-lab-pr">
                    {{ visible ? formattedBalance : '••••' }}
                </p>
            </div>
            <WalletBalanceToggle v-model="visible" />
        </div>
        <WalletRow class="border-t border-bord-pr" icon="wallet-02" :label="$t('wallet.wallet_address')" :description="address || '—'">
            <template #end>
                <WalletCopy v-if="address" :value="address" :label="$t('wallet.copy_wallet_address')" />
            </template>
        </WalletRow>
    </section>
</template>

<script setup>
import { ref } from 'vue';
import WalletBalanceToggle from './WalletBalanceToggle.vue';
import WalletCopy from './WalletCopy.vue';
import WalletRow from './WalletRow.vue';

defineProps({ formattedBalance: String, address: String });
const visible = ref(!localStorage.getItem('hide_wallet_balance'));
</script>
