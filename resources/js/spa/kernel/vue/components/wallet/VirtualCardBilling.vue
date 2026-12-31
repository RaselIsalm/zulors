<template>
    <fieldset class="billing-grid">
        <label v-for="key in fields" :key="key" class="block min-w-0 text-sm" :class="{ wide: ['country', 'line1', 'name'].includes(key) }">
            {{ $t('virtual_cards.' + key) }}
            <select v-if="key === 'country'" v-model="billing.country" v-bind="validation(key)" required class="field border-bord-pr bg-bg-pr font-medium" autocomplete="country" @change="billing.state = ''">
                <option value="" disabled>{{ $t('virtual_cards.select_option') }}</option>
                <option v-for="(name, code) in countries" :key="code" :value="code">{{ flag(code) }} {{ name }}</option>
            </select>
            <select v-else-if="key === 'state' && billing.country === 'BD'" v-model="billing.state" v-bind="validation(key)" required class="field border-bord-pr bg-bg-pr" autocomplete="address-level1">
                <option value="" disabled>{{ $t('virtual_cards.select_option') }}</option>
                <option v-if="billing.state && !divisions.includes(billing.state)" :value="billing.state">{{ billing.state }}</option>
                <option v-for="area in divisions" :key="area">{{ area }}</option>
            </select>
            <input v-else :readonly="key === 'name'" v-model.trim="billing[key]" v-bind="validation(key)" :autocomplete="autocomplete[key]" :maxlength="lengths[key] || 100"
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
const autocomplete = { name: 'off', line1: 'address-line1', line2: 'address-line2', state: 'address-level1', city: 'address-level2', postcode: 'postal-code' };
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
.billing-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .65rem .75rem; }
.wide { grid-column: 1 / -1; }
.field:read-only:not(select) { color: var(--color-lab-sc); }
.field:focus-visible { outline: 2px solid var(--color-brand-900); outline-offset: 1px; }
@media (max-width: 359px) { .billing-grid { grid-template-columns: 1fr; } }
.field { display: block; width: 100%; min-height: 44px; border-width: 1px; border-radius: .75rem; margin-top: .25rem; padding: .5rem; font-size: 1rem; }
</style>
