<template>
    <div class="pb-24">
        <Toolbar :title="$t('wallet.wallet_page')" :back-label="$t('virtual_cards.back')" @close="walletContent.goBack()" />
        <div class="mx-auto max-w-lg px-4 pb-4">
            <WalletContent ref="walletContent" :wallet-store="walletStore" />
        </div>
    </div>
</template>

<script setup>
import { ref } from 'vue';
import { useWalletStore } from '@M/store/wallet/wallet.store.js';
import Toolbar from '@M/components/layout/Toolbar.vue';
import WalletContent from '@/kernel/vue/components/wallet/WalletContent.vue';

const walletStore = useWalletStore();
const walletContent = ref(null);
</script>
