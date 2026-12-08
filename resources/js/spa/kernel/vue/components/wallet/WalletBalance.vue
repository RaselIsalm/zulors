<template>
    <section class="overflow-hidden rounded-xl border border-bord-pr bg-bg-pr">
        <div class="flex items-center justify-between gap-3 px-3 py-2.5">
            <div class="min-w-0">
                <p class="text-par-s text-lab-sc">{{ $t('wallet.current_balance') }}</p>
                <p class="mt-1 wrap-anywhere text-3xl font-semibold tabular-nums text-lab-pr">
                    {{ visible ? formattedBalance : '••••' }}
                </p>
            </div>
            <button type="button" class="inline-flex size-11 shrink-0 items-center justify-center rounded-lg text-lab-sc hover:bg-fill-fv focus-visible:outline-2 focus-visible:outline-brand-900"
                :aria-label="$t(visible ? 'wallet.hide_balance' : 'wallet.show_balance')" @click="toggle">
                <SvgIcon :name="visible ? 'eye-off' : 'eye'" type="line" classes="size-5" aria-hidden="true" />
            </button>
        </div>
        <WalletRow class="border-t border-bord-pr" icon="wallet-02" :label="$t('wallet.wallet_address')" :description="address || '—'">
            <template #end>
                <WalletCopy v-if="address" :value="address" :label="$t('wallet.copy_wallet_address')" />
            </template>
        </WalletRow>
    </section>
</template>

<script setup>
import { onMounted, ref } from 'vue';
import SvgIcon from '@/kernel/vue/components/icons/SvgIcon.vue';
import WalletCopy from './WalletCopy.vue';
import WalletRow from './WalletRow.vue';

defineProps({ formattedBalance: String, address: String });
const visible = ref(true);

onMounted(() => { visible.value = !localStorage.getItem('hide_wallet_balance'); });

function toggle() {
    visible.value = !visible.value;
    if (visible.value) localStorage.removeItem('hide_wallet_balance');
    else localStorage.setItem('hide_wallet_balance', '1');
}
</script>
