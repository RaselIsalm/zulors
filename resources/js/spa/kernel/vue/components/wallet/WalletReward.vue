<template>
    <div class="overflow-hidden rounded-xl border border-bord-pr bg-bg-pr">
        <WalletRow actionable aria-haspopup="dialog" :aria-expanded="open" icon="stars-01"
            :label="$t('wallet.monthly_reward')" :description="$t('wallet.reward_posts', progress)" @click="open = true" />
        <div v-if="progress.status === 'ready'" class="flex justify-end border-t border-bord-pr px-3 py-2">
            <WalletButton icon="stars-01" :label="$t('wallet.claim_reward_amount', progress)" :busy="claiming" @click="claim" />
        </div>
    </div>
    <WalletDialog v-if="open" :title="$t('wallet.monthly_reward')" icon="stars-01" :busy="claiming" @close="open = false">
        <p class="text-par-s text-lab-sc">{{ $t('wallet.reward_description', progress) }}</p>
        <div class="mt-2 divide-y divide-bord-pr">
            <WalletRow icon="calendar-check-01" :label="$t('wallet.reward_account_age')" :description="$t('wallet.reward_days', progress)" />
            <WalletRow icon="publication-01" :label="$t('wallet.reward_valid_posts')" :description="$t('wallet.reward_posts', progress)" />
        </div>
        <p v-if="progress.status !== 'ready'" class="border-t border-bord-pr pt-3 text-par-s text-lab-sc" role="status">
            {{ $t(progress.status === 'claimed' ? 'wallet.reward_claimed' : 'wallet.reward_locked') }}
        </p>
        <template #footer>
            <WalletButton secondary :label="$t('labels.close')" :disabled="claiming" @click="open = false" />
            <WalletButton v-if="progress.status === 'ready'" icon="stars-01" :label="$t('wallet.claim_reward')" :busy="claiming" @click="claim" />
        </template>
    </WalletDialog>
</template>

<script setup>
import { ref } from 'vue';
import WalletButton from './WalletButton.vue';
import WalletDialog from './WalletDialog.vue';
import WalletRow from './WalletRow.vue';

const props = defineProps({
    progress: { type: Object, required: true },
    claimReward: { type: Function, required: true },
});
const open = ref(false);
const claiming = ref(false);

async function claim() {
    if (claiming.value || props.progress.status !== 'ready') return;
    claiming.value = true;
    try {
        await props.claimReward();
    } finally {
        claiming.value = false;
    }
}
</script>
