<template>
    <ChatCallout iconName="message-question-circle" v-bind:title="$t('chat.chat_requests.title')" v-bind:description="$t('chat.chat_requests.description')"></ChatCallout>
    <Border></Border>
	<div class="block">
	<template v-if="(state.isLoading || pagination.isLoading) && isEmptyList">
		<div class="py-12 text-center">
			<p class="text-par-s text-lab-sc">{{ $t('labels.loading') }}...</p>
		</div>
	</template>
	<template v-else-if="pagination.error && isEmptyList">
		<div class="px-4 py-12 text-center" role="alert">
			<p class="text-par-s text-lab-sc">{{ pagination.error }}</p>
			<button type="button" class="mt-3 text-par-s font-medium text-brand-900" v-on:click="refreshRequests">{{ $t('labels.retry') }}</button>
		</div>
	</template>
	<template v-else-if="isEmptyList">
		<div class="py-24 text-center">
			<p class="text-par-s text-lab-sc">
				{{  $t('chat.no_chat_requests') }}
			</p>
		</div>
	</template>
	<template v-else>
		<RequestItem v-for="requestData in chatRequests" v-bind:requestData="requestData" v-bind:key="requestData.id"></RequestItem>
		<div ref="loadMoreSentinel" class="h-1 w-full" aria-hidden="true"></div>
		<div v-if="pagination.isLoading && chatRequests.length" class="px-4 py-4 text-center text-par-s text-lab-sc">{{ $t('labels.loading') }}...</div>
		<button v-else-if="pagination.error && chatRequests.length" type="button" class="block w-full px-4 py-4 text-center text-par-s text-brand-900" v-on:click="loadMore">{{ pagination.error }} · {{ $t('labels.retry') }}</button>
	</template>
    </div>
</template>

<script>
    import { defineComponent, onMounted, onUnmounted, reactive, computed, ref, nextTick, watch } from 'vue';
    
    import { useInboxStore } from '@M/store/chats/inbox.store.js';

    import ChatItemSkeleton from '@M/views/messenger/children/inbox/parts/ChatItemSkeleton.vue';
	import RequestItem from '@M/views/messenger/children/inbox/parts/RequestItem.vue';
    import ChatCallout from '@M/views/messenger/children/chat/parts/ChatCallout.vue';

    export default defineComponent({
        setup: function() {
            const state = reactive({
                isLoading: false
            });

            const inboxStore = useInboxStore();
			const loadMoreSentinel = ref(null);
			let loadMoreObserver = null;
			const pagination = computed(() => inboxStore.getListPagination('direct', 'requests'));
			const loadMore = () => inboxStore.fetchChatRequests({ append: true, preferCache: false });
			const refreshRequests = () => inboxStore.fetchChatRequests({ force: true, preferCache: false });
			const observeLoadMore = () => {
				nextTick(() => {
					loadMoreObserver?.disconnect();
					if(! loadMoreSentinel.value || typeof IntersectionObserver === 'undefined') return;
					loadMoreObserver = new IntersectionObserver((entries) => {
						if(entries.some(entry => entry.isIntersecting) && pagination.value.hasMore && ! pagination.value.isLoading && ! pagination.value.error) loadMore();
					}, { rootMargin: '320px' });
					loadMoreObserver.observe(loadMoreSentinel.value);
				});
			};
			watch([loadMoreSentinel, () => pagination.value.isLoading], observeLoadMore, { flush: 'post' });

			const chatRequests = computed(() => {
				return inboxStore.chatRequests;
			});

            onMounted(() => {
                let hasCachedRequests = inboxStore.hydrateChatRequestsCache() || chatRequests.value.length > 0;

                state.isLoading = ! hasCachedRequests;

				refreshRequests().finally(() => {
                    state.isLoading = false;
					observeLoadMore();
                });

				observeLoadMore();
            });

			onUnmounted(() => loadMoreObserver?.disconnect());

            return {
                state: state,
				chatRequests: chatRequests,
				isEmptyList: computed(() => {
                    return ! chatRequests.value.length;
                }),
				pagination: pagination,
				loadMore: loadMore,
				loadMoreSentinel: loadMoreSentinel,
				refreshRequests: refreshRequests,
            }
        },
        components: {
            ChatItemSkeleton: ChatItemSkeleton,
			RequestItem: RequestItem,
			ChatCallout: ChatCallout
        }
    });
</script>
