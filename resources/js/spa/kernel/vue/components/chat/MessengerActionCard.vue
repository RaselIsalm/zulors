<template>
	<RouterLink v-bind:to="to" class="flex min-h-20 items-center gap-3 rounded-xl border border-bord-pr bg-bg-pr px-3 py-3 text-left transition-colors hover:bg-fill-fv focus-visible:outline-2 focus-visible:outline-brand-900">
		<span class="flex size-10 shrink-0 items-center justify-center rounded-lg bg-fill-fv text-brand-900">
			<SvgIcon v-bind:name="iconName" type="line" classes="size-5" aria-hidden="true"></SvgIcon>
		</span>
		<span class="min-w-0 flex-1">
			<span class="block text-par-m font-normal text-lab-pr">{{ title }}</span>
			<span class="block text-par-s leading-relaxed text-lab-sc">{{ description }}</span>
		</span>
		<SvgIcon name="chevron-right" classes="size-4 shrink-0 text-lab-sc" aria-hidden="true"></SvgIcon>
	</RouterLink>
</template>

<script setup>
defineProps({
	to: { type: Object, required: true },
	iconName: { type: String, required: true },
	title: { type: String, required: true },
	description: { type: String, required: true },
});
</script>
