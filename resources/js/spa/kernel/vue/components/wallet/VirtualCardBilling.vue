<template>
    <fieldset class="space-y-4">
        <p class="text-sm text-lab-sc">{{ $t('virtual_cards.billing_help') }}</p>
        <label v-for="key in fields" :key="key" class="block text-sm">
            {{ $t('virtual_cards.' + key) }}
            <select v-if="key === 'country'" v-model="billing.country" v-bind="validation(key)" required class="field border-bord-pr bg-bg-pr" autocomplete="country" @change="billing.state = ''">
                <option value="" disabled>—</option>
                <option v-for="(name, code) in countries" :key="code" :value="code">{{ flag(code) }} {{ name }}</option>
            </select>
            <select v-else-if="key === 'state' && billing.country === 'BD'" v-model="billing.state" v-bind="validation(key)" required class="field border-bord-pr bg-bg-pr" autocomplete="address-level1">
                <option value="" disabled>—</option>
                <option v-for="area in divisions" :key="area">{{ area }}</option>
            </select>
            <input v-else v-model.trim="billing[key]" v-bind="validation(key)" :autocomplete="autocomplete[key]" :maxlength="lengths[key] || 100"
                :required="required(key)" class="field border-bord-pr bg-fill-fv">
            <span v-if="errors['billing.' + key]" :id="'billing-error-' + key" role="alert" class="block text-sm text-lab-pr">{{ errors['billing.' + key][0] }}</span>
        </label>
    </fieldset>
</template>

<script setup>
const props = defineProps({ countries: Object, errors: Object });
const billing = defineModel({ type: Object, required: true });
const fields = ['name', 'country', 'line1', 'line2', 'state', 'city', 'postcode'];
const divisions = ['Barishal', 'Chattogram', 'Dhaka', 'Khulna', 'Mymensingh', 'Rajshahi', 'Rangpur', 'Sylhet'];
const lengths = { name: 50, state: 80, city: 80, postcode: 16 };
const autocomplete = { name: 'name', line1: 'address-line1', line2: 'address-line2', state: 'address-level1', city: 'address-level2', postcode: 'postal-code' };
const flag = code => String.fromCodePoint(...[...code].map(c => 127397 + c.charCodeAt(0)));
function validation(key) {
    return props.errors['billing.' + key]
        ? { 'aria-invalid': 'true', 'aria-describedby': 'billing-error-' + key }
        : {};
}
function required(key) {
    if (key === 'state') return ['BD', 'US', 'IN', 'CA', 'AU'].includes(billing.value.country);
    if (key === 'postcode') return !['AE', 'HK', 'MO'].includes(billing.value.country);
    return key !== 'line2';
}
</script>

<style scoped>
.field { display: block; width: 100%; min-height: 44px; border-width: 1px; border-radius: .75rem; margin-top: .5rem; padding: .5rem; font-size: 1rem; }
</style>
