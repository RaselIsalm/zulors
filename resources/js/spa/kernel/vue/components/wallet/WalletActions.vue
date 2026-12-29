<template>
    <div class="divide-y divide-bord-pr overflow-hidden rounded-xl border border-bord-pr bg-bg-pr">
        <WalletRow actionable aria-haspopup="dialog" :aria-expanded="active === 'deposit'" icon="coins-stacked-01"
            :label="$t('wallet.deposit_money')" :description="$t('wallet.add_money_to_wallet')" @click="$emit('open', 'deposit')" />
        <WalletRow actionable aria-haspopup="dialog" :aria-expanded="active === 'transfer'" icon="send-01"
            :label="$t('wallet.transfer_money')" :description="$t('wallet.send_to_another')" @click="$emit('open', 'transfer')" />
        <WalletRow :href="$getRoute('business_wallet_create_cashout')" icon="credit-card-up"
            :label="$t('labels.withdrawal')" :description="$t('wallet.request_withdrawal')" />
        <WalletRow v-if="virtualCards" actionable icon="credit-card-up" :label="$t('virtual_cards.title')"
            :description="$t('virtual_cards.description')" @click="$emit('open', 'virtual-cards')" />
        <WalletRow actionable aria-haspopup="dialog" :aria-expanded="active === 'info'" icon="info-circle"
            :label="$t('wallet.wallet_info')" @click="$emit('open', 'info')" />
    </div>
</template>

<script setup>
import WalletRow from './WalletRow.vue';

defineProps({ active: String, virtualCards: Boolean });
defineEmits(['open']);
</script>
