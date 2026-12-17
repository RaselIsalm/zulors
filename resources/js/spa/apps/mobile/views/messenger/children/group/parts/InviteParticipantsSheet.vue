<template>
	<Teleport to="body">
		<div class="fixed inset-0 z-[1000] flex items-end bg-black/40" v-on:click.self="$emit('close')">
			<section class="flex max-h-[88dvh] w-full flex-col rounded-t-2xl bg-bg-pr" role="dialog" aria-modal="true" v-bind:aria-label="$t('chat.invite_participants')">
				<div class="shrink-0 border-b border-bord-pr px-4 py-4">
					<div class="flex items-start justify-between gap-3">
						<div>
							<h2 class="text-par-l font-semibold text-lab-pr">{{ $t('chat.invite_participants') }}</h2>
							<p class="mt-1 text-par-s text-lab-sc">{{ $t('chat.participant_add_rights') }}</p>
						</div>
						<button type="button" class="flex size-10 shrink-0 items-center justify-center rounded-full text-lab-sc hover:bg-fill-fv" v-on:click="$emit('close')" v-bind:aria-label="$t('labels.close')"><SvgIcon name="x-close" classes="size-5"></SvgIcon></button>
					</div>
					<div class="mt-4"><QuickSearch v-model.lazy="query" v-bind:placeholder="$t('chat.search_by_name')"></QuickSearch></div>
				</div>
			<div class="min-h-0 flex-1 overflow-y-auto">
				<div v-if="pending.length" class="border-b border-bord-pr p-4">
					<h3 class="mb-3 text-par-s font-semibold text-lab-sc">{{ $t('chat.pending_invitations') }}</h3>
					<div class="flex flex-wrap gap-3">
						<div v-for="item in pending" v-bind:key="item.id" class="flex w-16 flex-col items-center gap-1 text-center">
							<AvatarNormal v-bind:avatarSrc="item.relations.user.avatar_url"></AvatarNormal>
							<span class="w-full truncate text-cap-s text-lab-sc">{{ item.relations.user.name }}</span>
						</div>
					</div>
				</div>
			<div v-if="isSearching" class="p-8 text-center text-par-s text-lab-sc">{{ $t('labels.loading') }}...</div>
			<template v-else-if="invitees.length">
				<div v-for="item in invitees" v-bind:key="item.id" class="flex items-center gap-3 border-b border-bord-pr px-4 py-3" v-bind:class="item.meta.can_invite ? '' : 'opacity-50'">
					<AvatarNormal v-bind:avatarSrc="item.relations.user.avatar_url"></AvatarNormal>
					<div class="min-w-0 flex-1">
						<p class="truncate text-par-m font-medium text-lab-pr">{{ item.relations.user.name }}</p>
						<p class="truncate text-par-s text-lab-sc">@{{ item.relations.user.username }}</p>
					</div>
					<button v-if="item.meta.can_invite" type="button" class="flex size-10 items-center justify-center text-brand-900" v-on:click="toggle(item.id)" v-bind:aria-label="$t('chat.invite_participants')">
						<SvgIcon v-bind:name="selected.includes(item.id) ? 'check-circle' : 'square'" v-bind:type="selected.includes(item.id) ? 'solid' : 'line'" classes="size-6"></SvgIcon>
					</button>
					<span v-else class="text-cap-s text-lab-sc">{{ $t('chat.forbidden_to_invite') }}</span>
				</div>
			</template>
			<div v-else-if="!isSearching" class="p-10 text-center text-par-s text-lab-sc">{{ $t('empty_state.no_results') }}</div>
			</div>
			<footer class="shrink-0 border-t border-bord-pr p-4 pb-safe-bottom">
				<p class="mb-3 text-par-s text-lab-sc">{{ $t('chat.invite_participants_description', { days: inviteDays }) }}</p>
				<PrimaryPillButton v-bind:buttonFluid="true" v-bind:loading="isSubmitting" v-bind:isDisabled="isSubmitting || !selected.length" v-bind:buttonText="`${$t('dd.chat_participant.send_invitation')} (${selected.length})`" v-on:click="sendInvitations"></PrimaryPillButton>
			</footer>
		</section>
		</div>
	</Teleport>
</template>

<script setup>
import { computed, getCurrentInstance, onMounted, ref, watch } from 'vue';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
import { useGroupStore } from '@M/store/chats/group.store.js';
import QuickSearch from '@M/components/general/search/QuickSearch.vue';
import AvatarNormal from '@M/components/general/avatars/AvatarNormal.vue';
import PrimaryPillButton from '@M/components/inter-ui/buttons/PrimaryPillButton.vue';

const emit = defineEmits(['close']);
const store = useGroupStore();
const query = ref('');
const invitees = ref([]);
const pending = ref([]);
const selected = ref([]);
const isSearching = ref(false);
const isSubmitting = ref(false);
const appConfig = getCurrentInstance().appContext.config.globalProperties.$config;
const inviteDays = computed(() => appConfig('chat.group.invite_expire_days', 7));
let requestId = 0;

async function search() {
	const id = ++requestId;
	isSearching.value = true;
	try {
		const response = await colibriAPI().messenger().with({ chat_id: store.groupData.chat_id, query: query.value }).sendTo('groups/invite/search');
		if(id === requestId) invitees.value = response.data.data || [];
	} catch { if(id === requestId) invitees.value = []; }
	finally { if(id === requestId) isSearching.value = false; }
}

onMounted(async () => {
	await Promise.all([
		search(),
		colibriAPI().messenger().getFrom(`groups/${store.groupData.chat_id}/invite/pending`).then(response => { pending.value = response.data.data || []; }).catch(() => { pending.value = []; }),
	]);
});
watch(query, () => search());

function toggle(id) {
	selected.value = selected.value.includes(id) ? selected.value.filter(value => value !== id) : [...selected.value, id];
}

async function sendInvitations() {
	if(!selected.value.length || isSubmitting.value) return;
	isSubmitting.value = true;
	try {
		await colibriAPI().messenger().with({ chat_id: store.groupData.chat_id, ids: selected.value }).sendTo('groups/invite/send');
		toastSuccess(__t('toast.chat.invite_participants_sent'));
		await Promise.all([search(), colibriAPI().messenger().getFrom(`groups/${store.groupData.chat_id}/invite/pending`).then(response => { pending.value = response.data.data || []; })]);
		selected.value = [];
		emit('close');
	} catch (error) { if(error.response) toastError(error.response.data.message); }
	finally { isSubmitting.value = false; }
}
</script>
