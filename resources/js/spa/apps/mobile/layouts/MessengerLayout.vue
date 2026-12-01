<template>
	<MessengerRenderError v-if="renderFailed" v-on:retry="retryMessengerView" v-on:back="returnToInbox"></MessengerRenderError>
	<template v-else>
		<RouterView v-slot="{ Component, route }">
			<component
				v-bind:is="Component"
				v-bind:key="renderGeneration + ':' + (route.name === 'messenger_chat' ? `mobile-messenger-chat-pane:${route.params.chat_id || ''}` : route.fullPath)"></component>
		</RouterView>

		<ConfirmationModal></ConfirmationModal>

		<ReportModal></ReportModal>

		<LightboxPlayer></LightboxPlayer>

		<ChatMediaViewer :register-back="registerNativeBackHandler"></ChatMediaViewer>

		<CallOverlay v-bind:callStore="callStore"></CallOverlay>
	</template>
</template>

<script>
	import { defineComponent, onErrorCaptured, onMounted, onUnmounted, ref, watch } from 'vue';
	import { useRoute, useRouter } from 'vue-router';
	import { useAuthStore } from '@M/store/auth/auth.store.js';
	import { useInboxStore } from '@M/store/chats/inbox.store.js';
	import { useCallStore } from '@M/store/calls/call.store.js';
	import useToastNotificationStore from '@M/store/toast/toast.store.js';
	import { colibriSounds } from '@/kernel/services/sounds/index.js';
	import { routeRealtimeNotification } from '@/kernel/services/realtime/notification-router.js';
	import BRD from '@/kernel/websockets/brd/index.js';
	import { markStartupEvent } from '@/kernel/services/startup/index.js';

	import ConfirmationModal from '@M/components/general/modals/prompt/ConfirmationModal.vue';

	import ReportModal from '@M/components/reports/ReportModal.vue';
	import LightboxPlayer from '@M/components/lightbox/LightboxPlayer.vue';
	import ChatMediaViewer from '@/kernel/vue/components/chat/ChatMediaViewer.vue';
	import { registerNativeBackHandler } from '@M/core/services/native-back/index.js';
	import CallOverlay from '@/kernel/vue/components/calls/CallOverlay.vue';
	import MessengerRenderError from '@/kernel/vue/components/chat/MessengerRenderError.vue';

	export default defineComponent({
		setup: function() {
			const authStore = useAuthStore();
			const inboxStore = useInboxStore();
			const callStore = useCallStore();
			const toastStore = useToastNotificationStore();
			const route = useRoute();
			const router = useRouter();
			const renderFailed = ref(false);
			const renderGeneration = ref(0);
			let isListening = false;

			onErrorCaptured((error, instance, info) => {
				if(! renderFailed.value) {
					renderFailed.value = true;
					markStartupEvent('messenger_view_render_failed', {
						variant: 'mobile',
						route: route.name ?? null,
						component: instance?.$options?.name ?? null,
						phase: String(info ?? 'unknown').slice(0, 80),
						errorType: String(error?.name ?? 'Error').slice(0, 40)
					});
				}

				return false;
			});

			const retryMessengerView = () => {
				renderGeneration.value++;
				renderFailed.value = false;
			};

			const returnToInbox = async () => {
				renderGeneration.value++;
				renderFailed.value = false;

				try {
					await router.push({ name: 'messenger_inbox' });
				} catch(error) {
					renderFailed.value = true;
				}
			};

			const getAuthChannel = () => {
				return BRD.getChannel('AUTH_USER', [authStore.userData.id]);
			};

			const getActiveChatId = () => {
				return inboxStore.activeChatId || (['messenger_chat', 'messenger_group'].includes(route.name) ? route.params.chat_id : null);
			};

			const syncActiveChatFromRoute = () => {
				if(['messenger_chat', 'messenger_group'].includes(route.name) && route.params.chat_id) {
					inboxStore.setActiveChatId(route.params.chat_id);
				}
				else {
					inboxStore.setActiveChatId(null);
				}
			};

			const getChatToastText = (messageData = {}) => {
				let senderName = messageData.relations?.user?.name || __t('chat.new_message_prefix');
				let previewText = inboxStore.getMessagePreview(messageData, false) || __t('labels.message');

				return `${senderName}: ${previewText}`;
			};

			const syncMessengerInbox = (event) => {
				routeRealtimeNotification(event, {
					callStore,
					inboxStore,
					toastStore,
					sounds: colibriSounds,
					authUserId: authStore.userData.id,
					activeChatId: getActiveChatId(),
					getChatToastText,
				});
			};

			const syncCallFromRoute = () => {
				callStore.bootstrapFromRouteOrCurrentCall({
					chatId: getActiveChatId(),
					callUuid: route.query.call || null,
					action: route.query.action || null,
					intent: route.query.intent || null
				}).catch(() => {});
			};

			const reconcileVisibleCall = () => {
				if(! callStore.isVisible) {
					return;
				}

				callStore.reconcileActiveCall({
					setupIfNeeded: true
				}).catch(() => {});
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
				if(window.ColibriBRD && authStore.userData) {
					ColibriBRD.private(getAuthChannel()).notification(syncMessengerInbox);
					isListening = true;
				}

				syncActiveChatFromRoute();
				syncCallFromRoute();
				window.addEventListener('colibri:ws-status', handleWSStatus);
				window.addEventListener('focus', reconcileVisibleCall);
				window.addEventListener('zulors:app-resume', reconcileVisibleCall);
				document.addEventListener('visibilitychange', handleVisibilityChange);
			});

			onUnmounted(() => {
				if(isListening && window.ColibriBRD && authStore.userData) {
					ColibriBRD.private(getAuthChannel()).stopListeningForNotification(syncMessengerInbox);
				}

				window.removeEventListener('colibri:ws-status', handleWSStatus);
				window.removeEventListener('focus', reconcileVisibleCall);
				window.removeEventListener('zulors:app-resume', reconcileVisibleCall);
				document.removeEventListener('visibilitychange', handleVisibilityChange);
				inboxStore.setActiveChatId(null);
			});

			watch(() => route.fullPath, () => {
				syncActiveChatFromRoute();
				syncCallFromRoute();
				reconcileVisibleCall();
			});

			return {
				registerNativeBackHandler,
				callStore: callStore,
				renderFailed: renderFailed,
				renderGeneration: renderGeneration,
				retryMessengerView: retryMessengerView,
				returnToInbox: returnToInbox
			};
		},
		components: {
			ConfirmationModal: ConfirmationModal,
			ReportModal: ReportModal,
			LightboxPlayer: LightboxPlayer,
			ChatMediaViewer: ChatMediaViewer,
			CallOverlay: CallOverlay,
			MessengerRenderError: MessengerRenderError
		}
	});
</script>
