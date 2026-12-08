<template>
    <WalletDialog :title="$t('wallet.wallet_info')" icon="wallet-02" @close="$emit('close')">
        <dl class="divide-y divide-bord-pr">
            <div class="flex min-h-14 items-center gap-3 py-2">
                <SvgIcon name="wallet-02" type="line" classes="size-5 shrink-0 text-lab-sc" aria-hidden="true" />
                <div class="min-w-0 flex-1">
                    <dt class="text-par-s text-lab-sc">{{ $t('wallet.wallet_address') }}</dt>
                    <dd class="wrap-anywhere text-par-m text-lab-pr">{{ address || '—' }}</dd>
                </div>
                <WalletCopy v-if="address" :value="address" :label="$t('wallet.copy_wallet_address')" />
            </div>
            <div class="flex min-h-14 items-center gap-3 py-2">
                <SvgIcon name="coins-stacked-01" type="line" classes="size-5 shrink-0 text-lab-sc" aria-hidden="true" />
                <div class="min-w-0">
                    <dt class="text-par-s text-lab-sc">{{ $t('labels.currency') }}</dt>
                    <dd class="wrap-anywhere text-par-m text-lab-pr">{{ currencyLabel }}</dd>
                </div>
            </div>
        </dl>
        <p class="border-y border-bord-pr py-3 text-par-s leading-relaxed text-lab-sc" v-html="$t('wallet.about_wallet_text', { wallet_name: $embedder('config.wallet.name'), about_link: $embedder('config.wallet.about_link') })"></p>
        <WalletRow icon="mail-04" :label="$t('wallet.support_team')">
            <template #description>
                <a v-if="supportEmail" class="text-brand-900 hover:underline" :href="'mailto:' + supportEmail">{{ supportEmail }}</a>
            </template>
        </WalletRow>
        <WalletRow icon="help-circle" :label="$t('labels.help_center')" :href="$getRoute('help_center')" target="_blank" rel="noopener noreferrer" />
    </WalletDialog>
</template>

<script setup>
import { computed } from 'vue';
import SvgIcon from '@/kernel/vue/components/icons/SvgIcon.vue';
import WalletCopy from './WalletCopy.vue';
import WalletDialog from './WalletDialog.vue';
import WalletRow from './WalletRow.vue';

const props = defineProps({ address: String, currency: Object });
defineEmits(['close']);

const supportEmail = embedder('contacts.support_email');
const currencyLabel = computed(() => {
    const { name, symbol } = props.currency ?? {};
    return name && symbol ? `${name} (${symbol})` : name || symbol || '—';
});
</script>
