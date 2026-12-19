<template>
	<CallOverlay v-bind:callStore="callStore"></CallOverlay>
</template>

<script>
	import { defineComponent, onMounted, onUnmounted, watch } from 'vue';
	import { useRoute } from 'vue-router';
	import { useAuthStore } from '@M/store/auth/auth.store.js';
	import { useCallStore } from '@M/store/calls/call.store.js';
	import BRD from '@/kernel/websockets/brd/index.js';
	import CallOverlay from '@/kernel/vue/components/calls/CallOverlay.vue';

	export default defineComponent({
		setup: function() {
			const authStore = useAuthStore();
			const callStore = useCallStore();
			const route = useRoute();
			let isListening = false;

			const authChannel = () => BRD.getChannel('AUTH_USER', [authStore.userData.id]);

			const handleAuthNotification = (event = {}) => {
				if(event.type === 'call.notification') {
					callStore.handleNotification(event.data);
				}
			};

			const syncCallFromRoute = () => {
				const chatId = ['messenger_chat', 'messenger_group'].includes(route.name)
					? route.params.chat_id
					: null;

				callStore.bootstrapFromRouteOrCurrentCall({
					chatId: chatId || null,
					callUuid: route.query.call || null,
					action: route.query.action || null,
					intent: route.query.intent || null
				}).catch(() => {});
			};

			const reconcileVisibleCall = () => {
				if(callStore.isVisible) {
					callStore.reconcileActiveCall({ setupIfNeeded: true }).catch(() => {});
				}
			};

			const handleWSStatus = (event) => {
				if(event?.detail?.connected) {
					reconcileVisibleCall();
				}
			};

			const handleVisibilityChange = () => {
				if(document.visibilityState === 'visible') {
					reconcileVisibleCall();
				}
			};

			onMounted(() => {
				if(window.ColibriBRD && authStore.userData?.id) {
					ColibriBRD.private(authChannel()).notification(handleAuthNotification);
					isListening = true;
				}

				syncCallFromRoute();
				window.addEventListener('colibri:ws-status', handleWSStatus);
				window.addEventListener('focus', reconcileVisibleCall);
				window.addEventListener('zulors:app-resume', reconcileVisibleCall);
				document.addEventListener('visibilitychange', handleVisibilityChange);
			});

			onUnmounted(() => {
				if(isListening && window.ColibriBRD && authStore.userData?.id) {
					ColibriBRD.private(authChannel()).stopListeningForNotification(handleAuthNotification);
				}

				window.removeEventListener('colibri:ws-status', handleWSStatus);
				window.removeEventListener('focus', reconcileVisibleCall);
				window.removeEventListener('zulors:app-resume', reconcileVisibleCall);
				document.removeEventListener('visibilitychange', handleVisibilityChange);
			});

			watch(() => route.fullPath, () => {
				syncCallFromRoute();
				reconcileVisibleCall();
			});

			return { callStore: callStore };
		},
		components: { CallOverlay: CallOverlay }
	});
</script>
