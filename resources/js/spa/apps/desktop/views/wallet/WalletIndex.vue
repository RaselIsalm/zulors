<template>
    <div class="my-top-offset px-4 pb-10 sm:px-0">
        <div class="mb-5">
            <PageTitle has-back :navigate-back="false" :title-text="$t('wallet.wallet_page')"
                :back-label="$t('virtual_cards.back')" @back="walletContent.goBack()" />
        </div>
        <div class="w-full" :class="$route.query.action === 'virtual-cards' ? 'cards-width' : 'max-w-lg'">
            <WalletContent ref="walletContent" :wallet-store="walletStore" />
        </div>
    </div>
</template>

<script setup>
import { ref } from 'vue';
import { useWalletStore } from '@D/store/wallet/wallet.store.js';
import PageTitle from '@D/components/layout/PageTitle.vue';
import WalletContent from '@/kernel/vue/components/wallet/WalletContent.vue';

const walletStore = useWalletStore();
const walletContent = ref(null);
</script>

<style scoped>
.cards-width { max-width: min(64rem, calc(100vw - var(--spacing-page-offset, 340px) - 1rem)); }
</style>
