<template>
    <div class="block">
        <div class="py-4 px-4">
            <div class="mb-6">
                <PageTitle
                    v-bind:hasBack="true"
                    v-bind:navigateBack="false"
                    v-on:back="closeInfo"
                v-bind:titleText="$t('labels.information')"></PageTitle>
            </div>

            <ChatOverview></ChatOverview>
        </div>
        <Border height="h-3" bg="bg-fill-qt" opacity="opacity-70"></Border>
        <div class="py-4">
            <ChatParticipants v-bind:chatData="chatData"></ChatParticipants>
        </div>
        <Border height="h-3" bg="bg-fill-qt" opacity="opacity-70"></Border>
		<div v-if="!isGroup" class="px-4 py-3">
			<ChatMuteSettings
			    v-bind:isOpen="muteState.isOpen"
			    v-bind:isMuted="Boolean(chatData.meta?.is_muted)"
			    v-bind:isSubmitting="muteState.isSubmitting"
			    v-on:open="openMuteDialog"
			    v-on:close="closeMuteDialog"
			    v-on:confirm="muteNotifications"
			    v-on:unmute="unmuteNotifications"></ChatMuteSettings>
		</div>
		<Border v-if="!isGroup" height="h-3" bg="bg-fill-qt" opacity="opacity-70"></Border>

        <ModalRowButton v-if="chatData.meta?.is_archived" v-on:click="unarchiveChat" v-bind:buttonText="$t('chat.unarchive_chat')" iconName="archive"></ModalRowButton>
        <ModalRowButton v-else v-on:click="archiveChat" v-bind:buttonText="$t('chat.archive_chat')" iconName="archive"></ModalRowButton>

        <ModalRowButton v-on:click="clearConversation" v-bind:buttonText="$t('chat.clear_conversation')" iconName="brush-03"></ModalRowButton>

        <ModalRowButton v-if="! isBlocked" v-on:click="reportInterlocutor" buttonRole="danger" v-bind:buttonText="$t('labels.report_this_user', { user_name: chatData.chat_info.name })" iconName="annotation-alert"></ModalRowButton>

        <ModalRowButton v-if="!isGroup" v-on:click="toggleBlockUser" buttonRole="danger" v-bind:buttonText="isBlockedByViewer ? $t('labels.unblock') : $t('labels.block_this_user', { user_name: chatData.chat_info.name })" iconName="slash-circle-01"></ModalRowButton>

        <ModalRowButton v-on:click="deleteChat" buttonRole="danger" v-bind:buttonText="isGroup ? $t('chat.delete_group') : $t('chat.delete_chat')" iconName="trash-04"></ModalRowButton>
        <Border height="h-3" bg="bg-fill-qt" opacity="opacity-70"></Border>
        <div class="px-4 py-4">
            <span class="text-lab-sc text-cap-l">
                {{ $t('chat.chat_created_date', { date: chatData.date?.iso || '' })}}
            </span>
        </div>
    </div>
</template>

<script>
    import ChatMuteSettings from '@/kernel/vue/components/chat/ChatMuteSettings.vue';
    import { useChatMuteSettings } from '@/kernel/vue/composables/useChatMuteSettings.js';
	import { computed, defineComponent, onMounted, onUnmounted } from 'vue';
    import { useChatStore } from '@D/store/chats/chat.store.js';
    import { colibriEventBus } from '@/kernel/events/bus/index.js';
    import { useRouter } from 'vue-router';
    import hotkeys from 'hotkeys-js';

    import ModalRowButton from '@D/components/inter-ui/buttons/ModalRowButton.vue';
    import ChatOverview from '@D/views/messenger/children/chat/parts/ChatOverview.vue';
    import ChatParticipants from '@D/views/messenger/children/chat/parts/participants/ChatParticipants.vue';
    import PageTitle from '@D/components/layout/PageTitle.vue';

	export default defineComponent({
        emits: ['close'],
		setup: function (props, context) {
            const router = useRouter();
            const chatStore = useChatStore();
            const muteSettings = useChatMuteSettings(chatStore);
            const chatData = computed(() => {
                return chatStore.chatData || {};
            });

            const closeInfo = () => {
                context.emit('close');
            }

            onMounted(() => {
                hotkeys('esc', () => {
                    if(!muteSettings.muteState.isOpen) closeInfo();
                });
            });

            onUnmounted(() => {
                hotkeys.unbind('esc');
            });

			return {
                chatData: chatData,
                ...muteSettings,
                closeInfo: closeInfo,
                isGroup: computed(() => {
                    return chatData.value.type == 'group';
                }),
                isBlocked: computed(() => {
                    return Boolean(chatData.value.chat_info?.meta?.relationship?.block?.blocking);
                }),
                isBlockedByViewer: computed(() => Boolean(chatData.value.chat_info?.meta?.relationship?.block?.is_blocked_by_viewer)),
                archiveChat: async () => {
                    await chatStore.archiveChat(chatData.value.chat_id);

                    chatData.value.meta.is_archived = true;

                    toastSuccess(__t('toast.chat.chat_archived'));
                },
                unarchiveChat: async () => {
                    await chatStore.unarchiveChat(chatData.value.chat_id);

                    chatData.value.meta.is_archived = false;

                    toastSuccess(__t('toast.chat.chat_unarchived'));
                },
                toggleBlockUser: () => {
                    const isCurrentlyBlocked = Boolean(chatData.value.chat_info?.meta?.relationship?.block?.is_blocked_by_viewer);
                    const prompt = isCurrentlyBlocked ? __t('prompt.unblock_user') : __t('prompt.block_user');

                    colibriEventBus.emit('confirmation-modal:open', {
                        title: prompt.title,
                        description: prompt.description,
                        confirmButtonText: prompt.confirm,
                        onConfirm: async () => {
                            try {
                                const isNowBlocked = await chatStore.blockChatParticipant();
                                toastSuccess(__t(isNowBlocked ? 'toast.chat.user_blocked' : 'toast.chat.user_unblocked'));
                                if(isNowBlocked) closeInfo();
                            }
                            catch(error) {
                                toastError(error);
                            }
                        }
                    });
                },
                clearConversation: () => {
                    closeInfo();

                    colibriEventBus.emit('confirmation-modal:open', {
                        title: __t('prompt.clear_conversation.title'),
                        description: __t('prompt.clear_conversation.desc'),
                        confirmButtonText: __t('prompt.clear_conversation.confirm'),
                        onConfirm: async () => {
                            try {
                                if(chatStore.chatMessages.length) {
                                    await chatStore.clearChatConversation();
                                }

                                toastSuccess(__t('toast.chat.chat_cleared'), 3000);
                            } catch (error) {
                                toastError(error, 3000);
                            }
                        }
                    });
                },
                deleteChat: () => {
                    closeInfo();

                    colibriEventBus.emit('confirmation-modal:open', {
                        title: __t('prompt.delete_chat.title'),
                        description: __t('prompt.delete_chat.desc'),
                        onConfirm: async () => {
                            try {
                                await chatStore.deleteChat(chatData.value.chat_id);

                                router.push({
                                    name: 'messenger_inbox'
                                });

                                toastSuccess(__t('toast.chat.chat_deleted'), 3000);
                            } catch (error) {
                                toastError(error, 3000);
                            }
                        }
                    });
                },
                reportInterlocutor: () => {
                    closeInfo();

                    colibriEventBus.emit('report:open', {
                        type: 'user',
                        reportableId: chatData.value.chat_info.id
                    });
                }
			};
		},
		components: {
            ChatMuteSettings,
            ChatOverview: ChatOverview,
            ModalRowButton: ModalRowButton,
            PageTitle: PageTitle,
            ChatParticipants: ChatParticipants
		}
	});
</script>
