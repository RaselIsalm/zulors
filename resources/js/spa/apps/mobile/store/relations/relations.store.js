import { defineStore } from 'pinia';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';

const useRelationsStore = defineStore('mobile_relations_store', {
    state: function() {
        return {
            blockedUsers: []
        }
    },
    actions: {
        muteUser: async function(userId) {
            return await colibriAPI().relations().with({
                muted_id: userId
            }).sendTo('mute/user').then((response) => {
                window.dispatchEvent(new CustomEvent('zulors:recommendations-invalidated', { detail: { userId: Number(userId) } }));
                return response.data.data;
            }).catch((error) => {
                return null;
            });
        },
        blockUser: async function(userId) {
            return await colibriAPI().relations().with({
                blocked_id: userId
            }).sendTo('block/user').then((response) => {
                if(typeof window !== 'undefined') {
                    window.dispatchEvent(new CustomEvent('zulors:recommendations-invalidated', {
                        detail: { userId: Number(userId) }
                    }));
                }

                return response.data.data;
            }).catch((error) => {
                return null;
            });
        },
        fetchBlockedUsers: async function() {
            return await colibriAPI().relations().getFrom('block/list').then((response) => {
                this.blockedUsers = response.data.data;
            }).catch((error) => {
                this.blockedUsers = [];
            });
        }
    }
});

export { useRelationsStore };
