import { defineStore } from 'pinia';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
import { useAuthStore } from '@M/store/auth/auth.store.js';

let unreadRequest = null;

const useNotificationsStore = defineStore('mobile_notifications_store', {
    state: function() {
		return {
			isOpen: false,
			unreadCount: {
				formatted: 0,
				raw: 0
			},
			notifications: []
		}
	},
    actions: {
		openNotifications: function() {
			this.isOpen = true;
		},
		closeNotifications: function() {
			this.isOpen = false;
		},
		fetchNotifications: async function(type = 'all') {
			await colibriAPI().notifications().getFrom(type).then((response) => {
				this.notifications = response.data.data;
			}).catch(() => {
				this.notifications = [];
			});
		},
		fetchUnreadCount: function() {
			const authStore = useAuthStore();
			const viewer = authStore.userData?.id;
			if (!viewer) return Promise.resolve(this.unreadCount);
			if (unreadRequest?.viewer === viewer) return unreadRequest.promise;

			const countAtStart = this.unreadCount;
			const promise = colibriAPI().notifications().getFrom('unread/count').then((response) => {
				if (viewer === authStore.userData?.id && this.unreadCount === countAtStart && response.data.data) {
					this.unreadCount = response.data.data;
				}
				return this.unreadCount;
			}).catch(() => this.unreadCount).finally(() => {
				if (unreadRequest?.promise === promise) unreadRequest = null;
			});
			unreadRequest = { viewer, promise };
			return promise;
		},
		deleteNotification: function(notificationId) {
			colibriAPI().notifications().with({
				notification_id: notificationId
			}).delete('delete');

			this.notifications = this.notifications.filter((notification) => notification.id !== notificationId);
		},
		setUnreadNotificationsCount: function(unreadCount) {
			this.unreadCount = unreadCount;
		}
    }
});

export { useNotificationsStore };
