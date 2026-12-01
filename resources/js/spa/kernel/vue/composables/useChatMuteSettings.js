import { onScopeDispose, reactive, watch } from 'vue';

export function useChatMuteSettings(chatStore) {
    const muteState = reactive({ isOpen: false, isSubmitting: false });
    let requestVersion = 0;

    function reset() {
        requestVersion += 1;
        muteState.isOpen = false;
        muteState.isSubmitting = false;
    }

    watch(() => chatStore.chatId, reset, { flush: 'sync' });
    onScopeDispose(reset);

    async function submit(minutes = null) {
        if(muteState.isSubmitting || !chatStore.chatId) return;
        if(minutes !== null && ![60, 480, 10080, 43200].includes(minutes)) return;

        const version = ++requestVersion;
        muteState.isSubmitting = true;
        try {
            const result = minutes === null
                ? await chatStore.unmuteConversation()
                : await chatStore.muteConversation(minutes);
            if(version !== requestVersion || result === false) return;

            muteState.isOpen = false;
            toastSuccess(__t(minutes === null ? 'toast.chat.notifications_unmuted' : 'toast.chat.notifications_muted'));
        } catch(error) {
            if(version === requestVersion) toastError(error);
        } finally {
            if(version === requestVersion) muteState.isSubmitting = false;
        }
    }

    return {
        muteState,
        openMuteDialog: () => { if(!muteState.isSubmitting) muteState.isOpen = true; },
        closeMuteDialog: () => { if(!muteState.isSubmitting) muteState.isOpen = false; },
        muteNotifications: (minutes) => submit(minutes),
        unmuteNotifications: () => submit(),
    };
}
