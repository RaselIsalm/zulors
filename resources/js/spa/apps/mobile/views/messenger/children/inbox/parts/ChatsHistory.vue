<template>
	<div class="px-4 pt-4" v-on:click="openSearch">
		<QuickSearch ref="quickSearch" v-model="searchQuery" v-on:cancel="cancelSearch" v-bind:placeholder="searchPlaceholder"></QuickSearch>
	</div>

	<template v-if="isSearchPanelOpen">
		<div class="pb-4">
			<template v-if="hasSearchQuery">
				<div v-if="state.isSearching" class="py-12 text-center">
					<p class="text-par-s text-lab-sc">
						{{ $t('labels.loading') }}...
					</p>
				</div>
				<template v-else>
					<div v-if="searchResults.chats.length" class="mb-2">
						<h4 class="px-4 py-3 text-par-s font-semibold text-lab-sc">
							{{ $t('chat.search_chats') }}
						</h4>
						<ChatItem v-for="chatData in searchResults.chats" v-bind:chatData="chatData" v-bind:key="chatData.chat_id" v-on:click="storeChatResultRecent(chatData)"></ChatItem>
					</div>

					<div v-if="searchResults.users.length" class="mb-2">
						<h4 class="px-4 py-3 text-par-s font-semibold text-lab-sc">
							{{ $t('chat.search_people') }}
						</h4>
						<SearchUserItem v-for="userData in searchResults.users" v-bind:key="userData.id" v-bind:userData="userData" v-on:select="openUserChat"></SearchUserItem>
					</div>

					<div v-if="state.searchError" class="px-4 py-12 text-center" role="alert">
						<p class="text-par-s text-lab-sc">{{ state.searchError }}</p>
					</div>
					<div v-else-if="isEmptySearchResults" class="py-12 text-center">
						<p class="text-par-s text-lab-sc">
							{{  $t('chat.no_chats_found') }}
						</p>
					</div>
				</template>
			</template>

			<template v-else>
			<div v-if="state.isBootstrapLoading" class="py-12 text-center">
				<p class="text-par-s text-lab-sc">
					{{ $t('labels.loading') }}...
				</p>
			</div>
				<template v-else>
					<div v-if="recentUsers.length" class="mb-2">
						<div class="flex items-center justify-between gap-4 px-4 py-3">
							<h4 class="text-par-s font-semibold text-lab-sc">
								{{ $t('chat.search_recent') }}
							</h4>
							<button v-if="recentUsers.length > 3" type="button" class="text-par-s font-medium text-brand-900" v-on:click="state.showAllRecents = ! state.showAllRecents">
								{{ state.showAllRecents ? $t('labels.show_less') : $t('chat.search_see_all') }}
							</button>
						</div>
						<SearchUserItem v-for="userData in visibleRecentUsers" v-bind:key="userData.id" v-bind:userData="userData" removable v-on:select="openUserChat" v-on:remove="removeRecent"></SearchUserItem>
					</div>

					<div v-if="suggestionUsers.length" class="mb-2">
						<h4 class="px-4 py-3 text-par-s font-semibold text-lab-sc">
							{{ $t('chat.search_more_suggestions') }}
						</h4>
						<SearchUserItem v-for="userData in suggestionUsers" v-bind:key="userData.id" v-bind:userData="userData" v-on:select="openUserChat"></SearchUserItem>
					</div>

					<div v-if="isEmptyBootstrap" class="py-12 text-center">
						<p class="text-par-s text-lab-sc">
							{{  $t('chat.no_chats_found') }}
						</p>
					</div>
				</template>
			</template>
		</div>
	</template>

	<template v-else-if="isEmptyInbox && (state.isLoading || pagination.isLoading)">
		<div class="py-12 text-center">
			<p class="text-par-s text-lab-sc">{{ $t('labels.loading') }}...</p>
		</div>
	</template>
	<template v-else-if="isEmptyInbox && pagination.error">
		<div class="px-4 py-12 text-center">
			<p class="text-par-s text-lab-sc">{{ pagination.error }}</p>
			<button type="button" class="mt-3 text-par-s font-medium text-brand-900" v-on:click="refreshHistory">{{ $t('labels.retry') }}</button>
		</div>
	</template>

	<template v-else-if="isEmptyInbox">
		<div class="py-16 text-center">
			<p class="text-par-s text-lab-sc">
				{{  $t('chat.no_chat_history') }}
			</p>
			<button type="button" class="mt-4 rounded-lg bg-brand-900 px-4 py-2 text-par-s font-semibold text-white" v-on:click="openSearch">
				{{ $t('chat.start_chat') }}
			</button>
		</div>
	</template>

	<template v-else>
		<template v-if="isSearching">
			<ChatItem v-if="localSearchResults.length > 0" v-for="chatData in localSearchResults" v-bind:chatData="chatData" v-bind:key="chatData.chat_id"></ChatItem>
			<div v-else class="py-16 text-center">
				<p class="text-par-s text-lab-sc">
					{{  $t('chat.no_chats_found') }}
				</p>
			</div>
		</template>
		<template v-else>
			<ChatItem v-for="chatData in chatsHistory" v-bind:chatData="chatData" v-bind:key="chatData.chat_id"></ChatItem>
			<div ref="loadMoreSentinel" class="h-1 w-full" aria-hidden="true"></div>
			<div v-if="pagination.isLoading && chatsHistory.length" class="px-4 py-4 text-center text-par-s text-lab-sc">
				{{ $t('labels.loading') }}...
			</div>
			<button v-else-if="pagination.error && chatsHistory.length" type="button" class="block w-full px-4 py-4 text-center text-par-s text-brand-900" v-on:click="loadMore">
				{{ pagination.error }} · {{ $t('labels.retry') }}
			</button>
		</template>
	</template>
</template>

<script>
	import { defineComponent, reactive, watch, onMounted, onUnmounted, ref, computed, nextTick } from 'vue';
	import { useRoute, useRouter } from 'vue-router';

	import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
	import { useInboxStore } from '@M/store/chats/inbox.store.js';
	import { useChatStore } from '@M/store/chats/chat.store.js';
	import { useInstantRevalidation } from '@/kernel/vue/composables/instant-revalidation/index.js';

	import ChatItemSkeleton from '@M/views/messenger/children/inbox/parts/ChatItemSkeleton.vue';
	import ChatItem from '@M/views/messenger/children/inbox/parts/ChatItem.vue';
	import SearchUserItem from '@M/views/messenger/children/inbox/parts/SearchUserItem.vue';
	import QuickSearch from '@M/components/general/search/QuickSearch.vue';

	export default defineComponent({
		props: {
			historyType: {
				type: String,
				default: 'chats'
			},
			searchCancelTick: {
				type: Number,
				default: 0
			}
		},
		emits: ['search-mode-change'],
		setup: function(props, context) {
			const searchQuery = ref('');
			const localSearchResults = ref([]);
			const searchResults = ref({
				chats: [],
				users: []
			});
			const inboxStore = useInboxStore();
			const chatStore = useChatStore();
			const route = useRoute();
			const router = useRouter();
			const quickSearch = ref(null);
			const initialHistoryType = props.historyType === 'groups' ? 'group' : 'all';
			const hasInitialHistory = (initialHistoryType === 'group' ? inboxStore.groupsHistory.length : inboxStore.chatsHistory.length) > 0
				|| inboxStore.hydrateChatsHistoryCache(initialHistoryType);
			const loadMoreSentinel = ref(null);
			let loadMoreObserver = null;
			let searchDebounceTimer = null;
			let historyLoadToken = 0;

			const state = reactive({
				isLoading: ! hasInitialHistory,
				isSearchOpen: false,
				isSearching: false,
				isBootstrapLoading: false,
				bootstrapLoaded: false,
				showAllRecents: false,
				openingUserId: null,
				isClosingSearch: false,
				searchError: ''
			});

			const chatsHistory = computed(() => props.historyType == 'groups' ? inboxStore.groupsHistory : inboxStore.chatsHistory);

			const isChatsHistory = computed(() => {
				return props.historyType === 'chats';
			});

			const refreshHistory = async () => {
				await Promise.allSettled([
					inboxStore.fetchChatsHistory({
						force: true,
						preferCache: false,
						type: isChatsHistory.value ? 'all' : 'group'
					}),
					inboxStore.fetchUnreadCount()
				]);
			};

			const pagination = computed(() => inboxStore.getListPagination(isChatsHistory.value ? 'all' : 'group'));
			const loadHistory = async () => {
				const requestToken = ++historyLoadToken;
				const listType = isChatsHistory.value ? 'all' : 'group';
				const hasCachedHistory = chatsHistory.value.length > 0 || inboxStore.hydrateChatsHistoryCache(listType);
				state.isLoading = ! hasCachedHistory;

				await refreshHistory();

				if(requestToken !== historyLoadToken) return;

				state.isLoading = false;
				observeLoadMore();
			};
			const loadMore = () => inboxStore.fetchChatsHistory({
				type: isChatsHistory.value ? 'all' : 'group',
				append: true,
				preferCache: false
			});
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

			useInstantRevalidation(refreshHistory, {
				interval: 60000,
				minDelay: 1500
			});

			const openSearch = async () => {
				if(state.isClosingSearch || !isChatsHistory.value) return;

				state.isSearchOpen = true;
				context.emit('search-mode-change', true);
				if(!state.bootstrapLoaded) fetchSearchBootstrap();
				await nextTick();
				quickSearch.value?.focus?.();
			};

			const clearNewChatQuery = () => {
				if(!route.query.new_chat) return;
				const query = { ...route.query };
				delete query.new_chat;
				router.replace({ name: route.name, params: route.params, query });
			};

			watch(() => route.query.new_chat, (requested, previous) => {
				if(requested && requested !== previous && isChatsHistory.value) {
					openSearch();
					clearNewChatQuery();
				}
			});

			const hasSearchQuery = computed(() => {
				return searchQuery.value.trim().length > 0;
			});

			const recentUsers = computed(() => {
				return inboxStore.messengerSearch.recents;
			});

			const suggestionUsers = computed(() => {
				return inboxStore.messengerSearch.suggestions;
			});

			const fetchSearchBootstrap = async () => {
				if(isChatsHistory.value) {
					let hasCachedBootstrap = inboxStore.hydrateMessengerSearchCache();

					state.isBootstrapLoading = ! hasCachedBootstrap && ! recentUsers.value.length && ! suggestionUsers.value.length;

					try {
						await inboxStore.fetchSearchBootstrap({
							preferCache: true
						});
						state.bootstrapLoaded = true;
					}
					catch(error) {
						// The search field remains usable even if suggestions cannot load.
					}
					finally {
						state.isBootstrapLoading = false;
					}
				}
			};

			watch(searchQuery, (queryValue) => {
				if(searchDebounceTimer) {
					window.clearTimeout(searchDebounceTimer);
				}

				if(! isChatsHistory.value) {
					localSearchResults.value = chatsHistory.value.filter((item) => {
							return String(item.chat_info?.name || '').toLowerCase().includes(queryValue.toLowerCase());
					});

					return;
				}

				if(state.isClosingSearch) {
					return;
				}
				if(! queryValue.trim() && ! state.isSearchOpen) return;

				state.isSearchOpen = true;
				context.emit('search-mode-change', true);
				searchResults.value = {
					chats: [],
					users: []
				};
				state.searchError = '';

				if(queryValue.trim().length === 0) {
					state.isSearching = false;
					return;
				}

				state.isSearching = true;

				searchDebounceTimer = window.setTimeout(async () => {
					const currentSearchQuery = queryValue.trim();

					try {
						const responseData = await inboxStore.searchMessenger(currentSearchQuery);

						if(searchQuery.value.trim() === currentSearchQuery) {
							searchResults.value = {
								chats: responseData.chats || [],
								users: responseData.users || []
							};
						}
					}
					catch(error) {
						if(searchQuery.value.trim() === currentSearchQuery) {
							state.searchError = error.response?.data?.message || 'Unable to search right now. Please try again.';
						}
					}
					finally {
						if(searchQuery.value.trim() === currentSearchQuery) {
							state.isSearching = false;
						}
					}
				}, 250);
            });

			watch(() => {
				return props.searchCancelTick;
			}, () => {
				cancelSearchToList();
			});

			watch(() => props.historyType, async () => {
				if(searchDebounceTimer) window.clearTimeout(searchDebounceTimer);
				searchQuery.value = '';
				localSearchResults.value = [];
				state.isSearchOpen = false;
				state.isSearching = false;
				state.searchError = '';
				await loadHistory();
			});

				onMounted(() => {
					loadHistory();

					observeLoadMore();

					if(isChatsHistory.value && inboxStore.hydrateMessengerSearchCache()) {
						state.bootstrapLoaded = true;
					}

					if(route.query.new_chat && isChatsHistory.value) {
						openSearch();
						clearNewChatQuery();
					}
	            });

			onUnmounted(() => loadMoreObserver?.disconnect());
			
			return {
				quickSearch: quickSearch,
				searchQuery: searchQuery,
				state: state,
				chatsHistory: chatsHistory,
				localSearchResults: localSearchResults,
				searchResults: searchResults,
				hasSearchQuery: hasSearchQuery,
				recentUsers: recentUsers,
				suggestionUsers: suggestionUsers,
				visibleRecentUsers: computed(() => {
					return (state.showAllRecents) ? recentUsers.value : recentUsers.value.slice(0, 3);
				}),
				isSearchPanelOpen: computed(() => {
					return isChatsHistory.value && state.isSearchOpen;
				}),
				isEmptySearchResults: computed(() => {
					return (! searchResults.value.chats.length && ! searchResults.value.users.length);
				}),
				isEmptyBootstrap: computed(() => {
					return (! recentUsers.value.length && ! suggestionUsers.value.length);
				}),
				isSearching: computed(() => {
					return searchQuery.value.length > 0;
				}),
				isEmptyInbox: computed(() => {
                    return chatsHistory.value.length === 0;
                }),
				pagination: pagination,
				loadMore: loadMore,
				loadMoreSentinel: loadMoreSentinel,
				refreshHistory: refreshHistory,
				cancelSearch: () => {
					cancelSearchToList();
				},
				openSearch: openSearch,
				removeRecent: async (userData) => {
					await inboxStore.deleteSearchRecent(userData.id).catch(() => {});
				},
				storeChatResultRecent: (chatData) => {
					if(! chatData.is_group && chatData.chat_info && chatData.chat_info.id) {
						inboxStore.storeSearchRecent(chatData.chat_info.id).catch(() => {});
					}
				},
				openUserChat: async (userData) => {
					if(state.openingUserId) {
						return;
					}

					state.openingUserId = userData.id;

					try {
						inboxStore.storeSearchRecent(userData.id).catch(() => {});

						const response = await colibriAPI().messenger().with({
							user_id: userData.id
						}).sendTo('chats/create');
						const chatData = response.data?.data;
						const chatId = chatData?.chat_id;

						if(! chatId) {
							throw new Error('The conversation could not be opened. Please try again.');
						}

						if(chatData.chat) {
							chatStore.primeChatDataFromInbox(chatData.chat);
						}

						await router.push({
							name: 'messenger_chat',
							params: { chat_id: chatId }
						});

						inboxStore.fetchChatsHistory({ force: true, preferCache: false }).catch(() => {});
					}
					catch(error) {
						toastError(error.response?.data?.message || error.message || __t('chat.blocked_user_message'));
					}
					finally {
						state.openingUserId = null;
					}
				},
				searchPlaceholder: computed(() => {
					return __t('chat.search');
				})
			};

			function cancelSearchToList() {
				state.isClosingSearch = true;

				if(searchDebounceTimer) {
					window.clearTimeout(searchDebounceTimer);
				}

				searchQuery.value = '';
				localSearchResults.value = [];
				searchResults.value = {
					chats: [],
					users: []
				};
				state.isSearchOpen = false;
				state.isSearching = false;
				state.searchError = '';
				state.showAllRecents = false;
				context.emit('search-mode-change', false);

				window.setTimeout(() => {
					state.isClosingSearch = false;
				}, 0);
			}
		},
		components: {
			ChatItemSkeleton: ChatItemSkeleton,
			ChatItem: ChatItem,
			SearchUserItem: SearchUserItem,
			QuickSearch: QuickSearch
		}
	});
</script>
