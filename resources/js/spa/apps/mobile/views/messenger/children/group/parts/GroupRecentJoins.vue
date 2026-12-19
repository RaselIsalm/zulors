<template>
	<section class="mt-4 rounded-xl border border-bord-pr bg-bg-pr p-4">
		<h3 class="mb-3 text-par-m font-semibold text-lab-pr">{{ $t('chat.recent_joins') }}</h3>
		<div v-if="isLoading" class="flex gap-3"><div v-for="n in 4" v-bind:key="n" class="size-10 animate-pulse rounded-full bg-fill-fv"></div></div>
		<div v-else-if="recentJoins.length" class="grid grid-cols-4 gap-3">
			<RouterLink v-for="item in recentJoins" v-bind:key="item.id" v-bind:to="{ name: 'profile_index', params: { id: item.relations.user.username } }" class="min-w-0 text-center">
				<AvatarNormal class="mx-auto" v-bind:avatarSrc="item.relations.user.avatar_url"></AvatarNormal>
				<span class="mt-1 block truncate text-cap-s text-lab-sc">{{ item.relations.user.name }}</span>
			</RouterLink>
		</div>
		<p v-else class="py-2 text-center text-par-s text-lab-sc">{{ $t('chat.no_recent_joins') }}</p>
	</section>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue';
import { useGroupStore } from '@M/store/chats/group.store.js';
import AvatarNormal from '@M/components/general/avatars/AvatarNormal.vue';

const store = useGroupStore();
const isLoading = ref(true);
const recentJoins = computed(() => store.groupRecentJoins);
onMounted(async () => { await store.fetchGroupRecentJoins(); isLoading.value = false; });
</script>
