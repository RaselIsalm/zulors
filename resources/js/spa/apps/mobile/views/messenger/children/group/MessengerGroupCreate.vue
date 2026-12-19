<template>
	<div class="flex min-h-screen items-center justify-center">
		<span class="inline-flex items-center gap-3 text-lab-sc">{{ $t('chat.creating_group') }} <span class="colibri-primary-animation"></span></span>
	</div>
</template>

<script setup>
import { onMounted } from 'vue';
import { useRouter } from 'vue-router';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';

const router = useRouter();

onMounted(async () => {
	try {
		const response = await colibriAPI().messenger().getFrom('groups/create');
		await router.replace({ name: 'messenger_group_edit', params: { chat_id: response.data.data.relations.chat.chat_id } });
	} catch (error) {
		if(error.response) toastError(error.response.data.message);
	}
});
</script>
