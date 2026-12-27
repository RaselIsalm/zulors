<template>
	<div class="relative shrink-0">
		<PrimaryIconButton v-on:click="openNotificationsModal" buttonColor="text-lab-pr" iconName="bell-01" iconType="line" iconAreaSize="11"></PrimaryIconButton>
		<span class="pointer-events-none absolute top-0 right-0">
			<BadgeCounter v-if="notificationsCount.raw" v-bind:count="notificationsCount.formatted"></BadgeCounter>
		</span>
	</div>
</template>

<script>
	import { defineComponent, onMounted, computed, onUnmounted } from 'vue';
	import { useNotificationsStore } from '@M/store/notifications/notifications.store.js';
	import { useAuthStore } from '@M/store/auth/auth.store.js';
	import { colibriSounds } from '@/kernel/services/sounds/index.js';
	import { useInstantRevalidation } from '@/kernel/vue/composables/instant-revalidation/index.js';
    import { useViewerNotifications } from '@/kernel/vue/composables/notifications/use-viewer-notifications.js';

	import PrimaryIconButton from '@M/components/inter-ui/buttons/PrimaryIconButton.vue';
	import BadgeCounter from '@M/components/general/counters/BadgeCounter.vue';

	export default defineComponent({
		setup: function() {
			const notificationsStore = useNotificationsStore();
			const authStore = useAuthStore();


			const notificationsCount = computed(() => {
                return notificationsStore.unreadCount;
            });



			const syncNativeNotifications = (event) => {
				if(event.type === 'main.notification') {
					notificationsStore.setUnreadNotificationsCount(event.data);

					if(colibriSounds.isNotificationsSoundEnabled()) {
						colibriSounds.notificationReceived();
					}
				}
			};

			useInstantRevalidation(() => {
				if (!document.hidden) return notificationsStore.fetchUnreadCount();
			}, { immediate: true });

            useViewerNotifications(authStore, syncNativeNotifications);

			return {
				notificationsCount: notificationsCount,
				openNotificationsModal: () => {
					notificationsStore.openNotifications();
				}
			};
		},
		components: {
			PrimaryIconButton: PrimaryIconButton,
			BadgeCounter: BadgeCounter
		}
	});
</script>
