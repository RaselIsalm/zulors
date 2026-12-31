<template>
    <button type="button" class="inline-flex size-11 shrink-0 items-center justify-center rounded-lg text-lab-sc hover:bg-fill-fv focus-visible:outline-2 focus-visible:outline-brand-900"
        :aria-label="$t(visible ? 'wallet.hide_balance' : 'wallet.show_balance')" @click="toggle">
        <SvgIcon :name="visible ? 'eye-off' : 'eye'" type="line" classes="size-5" aria-hidden="true" />
    </button>
</template>

<script setup>
import SvgIcon from '@/kernel/vue/components/icons/SvgIcon.vue';

const visible = defineModel({ type: Boolean, required: true });
function toggle() {
    const next = !visible.value;
    if (next) localStorage.removeItem('hide_wallet_balance');
    else localStorage.setItem('hide_wallet_balance', '1');
    visible.value = next;
}
</script>
