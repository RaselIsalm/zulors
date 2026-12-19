<template>
	<div class="block">
        <div class="px-4 pt-4">
            <QuickSearch v-on:cancel="handleSearchCancel" v-model.lazy="chatsSearchQuery" v-bind:placeholder="$t('chat.search')"></QuickSearch>
        </div>
        <ChatCallout iconName="archive" v-bind:title="$t('chat.archived_chats.title')" v-bind:description="$t('chat.archived_chats.description')"></ChatCallout>
        <Border></Border>
		<template v-if="isEmptyArchive && (state.isLoading || pagination.isLoading)">
			<div class="py-12 text-center text-par-s text-lab-sc">{{ $t('labels.loading') }}...</div>
		</template>
		<template v-else-if="isEmptyArchive && pagination.error">
			<div class="px-4 py-12 text-center" role="alert">
				<p class="text-par-s text-lab-sc">{{ pagination.error }}</p>
				<button type="button" class="mt-3 text-par-s font-medium text-brand-900" v-on:click="refreshArchive">{{ $t('labels.retry') }}</button>
			</div>
		</template>
		<template v-else-if="isEmptyArchive">
			<div class="py-24 text-center">
				<p class="text-par-s text-lab-sc">
					{{  $t('chat.no_chat_archive') }}
				</p>
			</div>
		</template>
		<template v-else>
			<template v-if="isSearching">
				<ChatItem v-if="searchResults.length" v-for="chatData in searchResults" v-bind:chatData="chatData" v-bind:key="chatData.chat_id"></ChatItem>

				<div v-else class="py-24 text-center">
					<p class="text-par-s text-lab-sc">
						{{  $t('chat.no_chats_found') }}
					</p>
				</div>
			</template>
			<template v-else>
                
				<ChatItem v-for="chatData in chatsArchive" v-bind:chatData="chatData" v-bind:key="chatData.chat_id"></ChatItem>
				<div ref="loadMoreSentinel" class="h-1 w-full" aria-hidden="true"></div>
				<div v-if="pagination.isLoading && chatsArchive.length" class="px-4 py-4 text-center text-par-s text-lab-sc">{{ $t('labels.loading') }}...</div>
				<button v-else-if="pagination.error && chatsArchive.length" type="button" class="block w-full px-4 py-4 text-center text-par-s text-brand-900" v-on:click="loadMore">{{ pagination.error }} · {{ $t('labels.retry') }}</button>
			</template>
		</template>
	</div>
</template>

<script>
    import { defineComponent, onMounted, onUnmounted, ref, computed, reactive, watch, nextTick } from 'vue';
    
    import { useInboxStore } from '@M/store/chats/inbox.store.js';

    import ChatItemSkeleton from '@M/views/messenger/children/inbox/parts/ChatItemSkeleton.vue';
    import ChatItem from '@M/views/messenger/children/inbox/parts/ChatItem.vue';
    import QuickSearch from '@M/components/general/search/QuickSearch.vue';
    import ChatCallout from '@M/views/messenger/children/chat/parts/ChatCallout.vue';

    export default defineComponent({
        setup: function() {
            const state = reactive({
                isLoading: false
            });

            const chatsSearchQuery = ref('');
            const inboxStore = useInboxStore();
            const searchResults = ref([]);
            const loadMoreSentinel = ref(null);
            let loadMoreObserver = null;
            const pagination = computed(() => inboxStore.getListPagination('direct', 'archive'));
            const loadMore = () => inboxStore.fetchChatsArchive({ append: true, preferCache: false });
            const refreshArchive = () => inboxStore.fetchChatsArchive({ force: true, preferCache: false });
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
            const chatsArchive = computed(() => {
                return inboxStore.chatsArchive;
            });
            
            const isSearching = computed(() => {
                return chatsSearchQuery.value.length > 0;
            });

            watch(chatsSearchQuery, (queryValue) => {
				searchResults.value = chatsArchive.value.filter((item) => {
					return String(item.chat_info?.name || '').toLowerCase().includes(queryValue.toLowerCase());
                });
            });

            onMounted(() => {
                let hasCachedArchive = inboxStore.hydrateChatsArchiveCache() || chatsArchive.value.length > 0;

                state.isLoading = ! hasCachedArchive;

                refreshArchive().finally(() => {
                    state.isLoading = false;
                    observeLoadMore();
                });

				observeLoadMore();
            });

			onUnmounted(() => loadMoreObserver?.disconnect());

            return {
                state: state,
                isSearching: isSearching,
                chatsArchive: chatsArchive,
                searchResults: searchResults,
                chatsSearchQuery: chatsSearchQuery,
                ChatCallout: ChatCallout,
                isEmptyArchive: computed(() => {
                    return ! chatsArchive.value.length;
                }),
				pagination: pagination,
				loadMore: loadMore,
				refreshArchive: refreshArchive,
				loadMoreSentinel: loadMoreSentinel,
                handleSearchCancel: () => {
                    chatsSearchQuery.value = '';
                    searchResults.value = [];
                }
            }
        },
        components: {
            ChatItemSkeleton: ChatItemSkeleton,
            ChatCallout: ChatCallout,
            QuickSearch: QuickSearch,
            ChatItem: ChatItem
        }
    });
</script>
