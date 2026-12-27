import { watch, onMounted, onUnmounted } from 'vue';

export function useViewerNotifications(auth, receive) {
    let channel;
    let actor;
    let listener;
    const detach = () => {
        channel?.stopListeningForNotification(listener);
        channel = null;
        actor = null;
    };
    const bind = () => {
        const id = auth.userData?.id ? String(auth.userData.id) : null;
        if (channel && actor === id) return;
        detach();
        if (!id || !window.ColibriBRD) return;
        actor = id;
        listener = event => { if (String(auth.userData?.id) === id) receive(event); };
        channel = window.ColibriBRD.private(`App.Models.User.${id}`);
        channel.notification(listener);
    };
    const connected = event => { if (event.detail?.connected) bind(); };
    const stop = watch(() => auth.userData?.id, bind);
    onMounted(() => { bind(); window.addEventListener('colibri:ws-status', connected); });
    onUnmounted(() => { stop(); detach(); window.removeEventListener('colibri:ws-status', connected); });
}
