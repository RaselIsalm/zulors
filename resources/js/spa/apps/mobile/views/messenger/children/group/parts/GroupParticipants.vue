<template>
	<ActionSheet v-bind:isMuted="true">
		<div class="mb-4 px-4 text-center">
			<SheetTitle v-bind:title="$t('chat.participants_count', { count: groupData.participants_count.formatted })"></SheetTitle>
			<div class="mt-2 flex items-center justify-between gap-3 text-left">
				<p class="text-par-n text-lab-sc">{{ canDeleteParticipants ? $t('chat.participant_remove_rights') : $t('chat.participant_add_rights') }}</p>
				<button v-if="canDeleteParticipants" type="button" class="shrink-0 text-par-s font-medium text-brand-900" v-on:click="state.selectMode = !state.selectMode">{{ state.selectMode ? $t('dd.done') : $t('dd.edit') }}</button>
			</div>
		</div>
		<div v-if="state.isLoading" class="block">
			<div class="flex-center h-24">
				<div class="colibri-primary-animation"></div>
			</div>
		</div>
		<div v-else>
			<ActionSheetGroup>
				<div class="block max-h-[500px] overflow-y-auto py-1">
				<ParticipantItem v-for="participantData in groupParticipants"
						v-bind:name="participantData.relations.user.name"
						v-bind:caption="$t('labels.was_online_at', { time: participantData.relations.user.last_active.time_ago })"
						v-bind:verified="participantData.relations.user.verified"
						v-bind:avatarSrc="participantData.relations.user.avatar_url"
				v-bind:username="participantData.relations.user.username">
						<template v-if="state.selectMode && canDeleteParticipants && !participantData.meta.is_admin">
							<button type="button" class="flex size-10 items-center justify-center text-brand-900" v-on:click="toggleParticipant(participantData.participant_id)" v-bind:aria-label="$t('dd.chat_participant.delete_participants')">
								<SvgIcon v-bind:name="selected.includes(participantData.participant_id) ? 'check-circle' : 'square'" v-bind:type="selected.includes(participantData.participant_id) ? 'solid' : 'line'" classes="size-6"></SvgIcon>
							</button>
						</template>
	
						<template v-if="participantData.meta.is_admin" v-slot:caption>
							<span class="text-par-n text-green-900">
								~ {{ $t('chat.group_admin') }}
								<template v-if="participantData.relations.user.is_auth_user">
									~ {{ $t('labels.you') }}
								</template>
							</span>
						</template>
						<template v-else-if="participantData.relations.user.is_auth_user" v-slot:caption>
							<span class="text-par-n text-green-900">
								~ {{ $t('labels.you') }}
							</span>
						</template>
					</ParticipantItem>
				</div>
			</ActionSheetGroup>
		</div>
		<div v-if="state.selectMode && canDeleteParticipants" class="mt-3">
			<button type="button" class="flex min-h-12 w-full items-center justify-between rounded-xl bg-bg-pr px-4 text-left font-medium text-red-900 disabled:opacity-50" v-bind:disabled="!selected.length || state.isSubmitting" v-on:click="removeParticipants">
				<span>{{ $t('dd.chat_participant.delete_participants') }} ({{ selected.length }})</span>
				<span v-if="state.isSubmitting" class="colibri-primary-animation"></span><SvgIcon v-else name="trash-04" classes="size-5"></SvgIcon>
			</button>
		</div>
	</ActionSheet>
</template>

<script>
		import { defineComponent, onMounted, computed, reactive, ref } from 'vue';
		import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
	import { useGroupStore } from '@M/store/chats/group.store.js';
	
	import ParticipantItem from '@M/views/messenger/children/chat/parts/participants/ParticipantItem.vue';
	import ActionSheet from '@M/components/general/sheets/ActionSheet.vue';
	import ActionSheetGroup from '@M/components/general/sheets/ActionSheetGroup.vue';
	import SheetTitle from '@M/components/general/sheets/SheetTitle.vue';

	export default defineComponent({
		props: {
			groupData: {
				type: Object,
				required: true
			}
		},
		setup: function (props, context) {
			const state = reactive({
				isLoading: true,
				isSubmitting: false,
				selectMode: false
            });

			const groupStore = useGroupStore();
			const groupParticipants = computed(() => {
                return groupStore.groupParticipants;
            });
			const selected = ref([]);
			const canDeleteParticipants = computed(() => Boolean(props.groupData.meta?.permissions?.can_delete_participant));

            onMounted(async () => {
                try {
                    await groupStore.fetchGroupParticipants();

                    state.isLoading = false;
                } catch (error) {
                    alert(error);
                }
            });

			return {
				groupParticipants: groupParticipants,
				selected: selected,
				canDeleteParticipants: canDeleteParticipants,
				state: state,
				toggleParticipant: (id) => {
					selected.value = selected.value.includes(id) ? selected.value.filter(item => item !== id) : [...selected.value, id];
				},
				removeParticipants: async () => {
					if(!selected.value.length || state.isSubmitting) return;
					state.isSubmitting = true;
					try {
						await colibriAPI().messenger().with({ chat_id: props.groupData.chat_id, ids: selected.value }).delete('groups/participant/delete');
						groupStore.groupParticipants = groupStore.groupParticipants.filter(item => !selected.value.includes(item.participant_id));
						selected.value = [];
						state.selectMode = false;
						toastSuccess('Participants have been deleted from this chat.');
					} catch(error) { if(error.response) toastError(error.response.data.message); }
					finally { state.isSubmitting = false; }
				}
			};
		},
		components: {
			ParticipantItem: ParticipantItem,
			ActionSheet: ActionSheet,
			ActionSheetGroup: ActionSheetGroup,
			SheetTitle: SheetTitle
		}
	});
</script>
