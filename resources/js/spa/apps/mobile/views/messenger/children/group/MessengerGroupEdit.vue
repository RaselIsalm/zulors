<template>
	<div class="min-h-screen bg-fill-qt">
		<Toolbar v-bind:title="editGroupData?.is_draft ? $t('chat.create_group') : $t('chat.edit_group')" v-on:close="$router.back()"></Toolbar>
		<Border></Border>
		<div v-if="state.isLoading" class="flex min-h-96 items-center justify-center"><span class="colibri-primary-animation"></span></div>
		<form v-else class="space-y-4 p-4" v-on:submit.prevent="submitForm">
			<div class="py-3 text-center">
				<div class="relative mx-auto mb-4 size-large-avatar">
					<AvatarLarge v-bind:hasBorder="false" v-bind:avatarSrc="editGroupData.avatar_url"></AvatarLarge>
					<button type="button" class="absolute -right-1 -top-1 flex size-10 items-center justify-center rounded-full bg-bg-pr text-brand-900 shadow" v-bind:disabled="state.isSubmitting" v-on:click="imageInput?.click()" v-bind:aria-label="$t('labels.edit')">
						<SvgIcon name="pencil-02" type="line" classes="size-5"></SvgIcon>
					</button>
				</div>
				<h1 class="text-title-3 font-bold text-lab-pr">{{ editGroupData.is_draft ? $t('chat.group_creator.title') : $t('chat.group_editor.title') }}</h1>
				<p class="mt-2 text-par-m text-lab-sc">{{ editGroupData.is_draft ? $t('chat.group_creator.description') : $t('chat.group_editor.description') }}</p>
			</div>
			<div class="rounded-xl border border-bord-pr bg-bg-pr p-4">
				<label class="mb-2 block text-par-m font-medium text-lab-pr" for="group-name">{{ $t('chat.forms.group_editor.name_placeholder') }}</label>
				<TextInput id="group-name" v-model.trim="formData.name" v-bind:textLength="100" v-bind:hasLabel="false" v-bind:placeholder="$t('chat.forms.group_editor.name_placeholder')"></TextInput>
			</div>
			<div v-if="!editGroupData.is_draft" class="rounded-xl border border-bord-pr bg-bg-pr p-4">
				<label class="mb-2 block text-par-m font-medium text-lab-pr" for="group-description">{{ $t('chat.about_group') }}</label>
				<TextInput id="group-description" v-model.trim="formData.description" v-bind:asText="true" v-bind:textLength="240" v-bind:hasLabel="false" v-bind:placeholder="$t('chat.forms.group_editor.description_placeholder')"></TextInput>
			</div>
			<div class="rounded-xl border border-bord-pr bg-bg-pr p-4">
				<SectionToggle iconName="globe-06" v-model.lazy="formData.visibility" v-bind:captionText="$t('chat.forms.group_editor.public_helper')" v-bind:titleText="$t('chat.forms.group_editor.public')"></SectionToggle>
			</div>
			<div v-if="state.uploadProgress" class="h-1 overflow-hidden rounded bg-fill-fv"><div class="h-full bg-brand-900" v-bind:style="{ width: `${state.uploadProgress}%` }"></div></div>
			<input ref="imageInput" type="file" accept="image/*" class="hidden" v-on:change="onAvatarSelect">
			<PrimaryPillButton class="w-full" v-bind:loading="state.isSubmitting" v-bind:disabled="state.isSubmitting || !formData.name.length" type="submit" v-bind:buttonText="editGroupData.is_draft ? $t('labels.continue') : $t('labels.save_changes')"></PrimaryPillButton>
		</form>
	</div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { AxiosAuth } from '@/kernel/services/axios/index.js';
import { directAssetImageUpload } from '@/kernel/services/media/r2-direct-asset-upload.js';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
import { useGroupStore } from '@M/store/chats/group.store.js';
import Toolbar from '@M/components/layout/Toolbar.vue';
import AvatarLarge from '@M/components/general/avatars/AvatarLarge.vue';
import TextInput from '@M/components/forms/TextInput.vue';
import SectionToggle from '@M/components/forms/SectionToggle.vue';
import PrimaryPillButton from '@M/components/inter-ui/buttons/PrimaryPillButton.vue';

const props = defineProps({ chat_id: { type: String, required: true } });
const router = useRouter();
const groupStore = useGroupStore();
const editGroupData = computed(() => groupStore.editGroupData);
const imageInput = ref(null);
const state = reactive({ isLoading: true, isSubmitting: false, uploadProgress: 0 });
const formData = reactive({ chat_id: props.chat_id, name: '', description: '', visibility: true });

onMounted(async () => {
	await groupStore.fetchEditGroup(props.chat_id);
	if(!editGroupData.value) return router.replace({ name: 'error_404' });
	formData.name = editGroupData.value.name || '';
	formData.description = editGroupData.value.description || '';
	formData.visibility = editGroupData.value.visibility === 'public';
	state.isLoading = false;
});

async function submitForm() {
	state.isSubmitting = true;
	try {
		await colibriAPI().messenger().with(formData).sendTo('groups/update');
		await router.replace({ name: 'messenger_group', params: { chat_id: props.chat_id } });
	} catch (error) {
		if(error.response) toastError(error.response.data.message);
	} finally { state.isSubmitting = false; }
}

async function onAvatarSelect(event) {
	const file = event.target.files?.[0];
	event.target.value = '';
	if(!file) return;
	state.isSubmitting = true;
	try {
		const result = await directAssetImageUpload({
			file, operation: 'group_avatar', chatId: props.chat_id,
			request: (action, payload) => AxiosAuth.post(`media-uploads/${action}`, payload),
			onStage: stage => { state.uploadProgress = stage.stage === 'uploading' ? 1 : 0; },
			onProgress: progress => { state.uploadProgress = progress; },
		});
		editGroupData.value.avatar_url = result.avatar_url;
	} catch (error) { toastError(error.response?.data?.message || error.message); }
	finally { state.uploadProgress = 0; state.isSubmitting = false; }
}
</script>
