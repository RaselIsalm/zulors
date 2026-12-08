<template>
    <div class="min-w-0">
        <label :for="id" class="mb-1 flex items-center gap-2 text-par-m text-lab-pr">
            <SvgIcon :name="icon" type="line" classes="size-4 shrink-0 text-lab-sc" aria-hidden="true" />
            {{ label }}
        </label>
        <component :is="multiline ? 'textarea' : 'input'" :id="id" :value="model"
            :type="multiline ? undefined : decimal ? 'number' : 'text'" :inputmode="decimal ? 'decimal' : undefined"
            :step="decimal ? 'any' : undefined"
            :placeholder="placeholder" :rows="multiline ? 2 : undefined"
            :aria-invalid="errors.length ? 'true' : undefined" :aria-describedby="describedBy || undefined"
            class="block min-h-11 w-full rounded-lg border bg-bg-pr px-3 py-2.5 text-par-m text-lab-pr focus-visible:outline-2 focus-visible:outline-brand-900"
            :class="errors.length ? 'border-red-900' : 'border-bord-pr'" @input="model = $event.target.value"
        />
        <div v-if="$slots.default" :id="id + '-help'" class="mt-1 text-par-s leading-relaxed text-lab-sc"><slot /></div>
        <p v-if="errors.length" :id="id + '-error'" class="mt-1 text-par-s text-red-900" role="alert">{{ errors[0] }}</p>
    </div>
</template>

<script setup>
import { computed, useId } from 'vue';
import SvgIcon from '@/kernel/vue/components/icons/SvgIcon.vue';

const props = defineProps({
    label: { type: String, required: true },
    icon: { type: String, required: true },
    placeholder: String,
    errors: { type: Array, default: () => [] },
    multiline: Boolean,
    decimal: Boolean,
});
const model = defineModel({ type: String, default: '' });
const slots = defineSlots();
const id = useId();
const describedBy = computed(() => [slots.default && id + '-help', props.errors.length && id + '-error'].filter(Boolean).join(' '));
</script>
