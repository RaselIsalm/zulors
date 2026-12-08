<template>
    <div class="my-top-offset px-4 pb-10 sm:px-0">
        <div class="mb-5">
            <PageTitle has-back :title-text="$t('wallet.wallet_page')" />
        </div>
        <div class="w-full max-w-lg">
            <WalletContent :wallet-store="walletStore" />
        </div>
    </div>
</template>

<script setup>
import { useWalletStore } from '@D/store/wallet/wallet.store.js';
import PageTitle from '@D/components/layout/PageTitle.vue';
import WalletContent from '@/kernel/vue/components/wallet/WalletContent.vue';

const walletStore = useWalletStore();
</script>
