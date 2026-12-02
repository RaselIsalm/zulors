                    <div class="mb-5 space-y-3">
                        <div class="relative">
                            <x-form.text-input
                                labelText="{{ __('business/ads.form.search_posts') }}"
                                wire:model.live.debounce.300ms="boostPostSearch"
                                name="boostPostSearch"
                                placeholder="{{ __('business/ads.form.search_posts_placeholder') }}">
                                <x-slot:feedbackInfo>
                                    {{ __('business/ads.form.search_posts_helper') }}
                                </x-slot:feedbackInfo>
                            </x-form.text-input>

                            @if($boostPostSearch !== '')
                                <button
                                    type="button"
                                    wire:click="clearBoostPostSearch"
                                    class="absolute right-3 top-[44px] rounded-full border border-bord-pr bg-bg-pr px-2 py-1 text-cap-s font-semibold text-lab-sc transition hover:bg-fill-fv"
                                >
                                    {{ __('business/ads.form.clear_search') }}
                                </button>
                            @endif
                        </div>

                        <button
                            type="button"
                            wire:click="openBoostPostPicker"
                            class="flex w-full items-center justify-between rounded-xl border border-bord-pr bg-bg-pr px-3 py-3 text-left transition hover:border-brand-900 hover:bg-fill-fv"
                        >
                            <span>
                                <strong class="block text-par-s font-semibold text-lab-pr2">{{ __('business/ads.form.select_a_post') }}</strong>
                                <span class="mt-0.5 block text-cap-l text-lab-sc">{{ __('business/ads.form.browse_all_posts_helper') }}</span>
                            </span>
                            <svg class="size-5 shrink-0 text-lab-sc" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                <path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 0 1 1.06.02L10 11.168l3.71-3.938a.75.75 0 1 1 1.08 1.04l-4.25 4.51a.75.75 0 0 1-1.08 0l-4.25-4.51a.75.75 0 1 1 .02-1.06Z" clip-rule="evenodd"></path>
                            </svg>
                        </button>

                        @if($boostPostPickerOpen)
                            <div class="rounded-2xl border border-bord-pr bg-bg-pr p-3 shadow-sm">
                                <div class="mb-3 flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between sm:gap-3">
                                    <div class="min-w-0">
                                        <strong class="block text-par-s font-bold text-lab-pr2">{{ __('business/ads.form.all_posts') }}</strong>
                                        <span class="mt-0.5 block text-cap-l text-lab-sc">{{ __('business/ads.form.browse_all_posts_helper') }}</span>
                                    </div>
                                    <button type="button" wire:click="closeBoostPostPicker" class="self-start rounded-lg border border-bord-pr px-2 py-1 text-cap-s font-semibold text-lab-sc hover:bg-fill-fv sm:shrink-0">
                                        {{ __('business/ads.form.close_picker') }}
                                    </button>
                                </div>

                                <div class="mb-3 grid gap-2 sm:grid-cols-[minmax(0,1fr)_auto]">
                                    <input
                                        type="search"
                                        wire:model.live.debounce.300ms="boostPostPickerSearch"
                                        class="h-11 w-full rounded-xl border border-bord-pr bg-fill-fv px-3 text-par-s text-lab-pr2 outline-hidden focus:border-brand-900"
                                        placeholder="{{ __('business/ads.form.search_all_posts_placeholder') }}"
                                        aria-label="{{ __('business/ads.form.search_all_posts') }}"
                                    >
                                    <select wire:model.live="boostPostPickerSort" class="h-11 w-full min-w-0 rounded-xl border border-bord-pr bg-fill-fv px-3 text-par-s text-lab-pr2 outline-hidden focus:border-brand-900 sm:w-auto" aria-label="{{ __('business/ads.form.sort_posts') }}">
                                        <option value="recent">{{ __('business/ads.form.sort_recent') }}</option>
                                        <option value="reach">{{ __('business/ads.form.sort_reach') }}</option>
                                    </select>
                                </div>

                                <div class="max-h-[28rem] space-y-2 overflow-y-auto pr-1">
                                    @forelse($boostPickerPosts as $boostPost)
                                        @php
                                            $isPickerSelected = (int) ($selectedSourcePost?->id ?? 0) === (int) $boostPost->id;
                                            $pickerMedia = $boostPost->media->first();
                                        @endphp
                                        <button
                                            type="button"
                                            wire:key="boost-post-picker-{{ $boostPost->id }}"
                                            wire:click="chooseBoostPost({{ $boostPost->id }})"
                                            wire:loading.attr="disabled"
                                            wire:target="chooseBoostPost"
                                            class="flex w-full min-w-0 flex-wrap items-start gap-3 rounded-xl border p-2.5 text-left transition hover:border-brand-900 hover:bg-fill-fv {{ $isPickerSelected ? 'border-brand-900 bg-fill-qt' : 'border-bord-pr' }}"
                                            aria-pressed="{{ $isPickerSelected ? 'true' : 'false' }}"
                                        >
                                            @if($pickerMedia && $pickerMedia->source_url)
                                                <img src="{{ $pickerMedia->type->isVideo() ? ($pickerMedia->thumbnail_url ?: $pickerMedia->source_url) : $pickerMedia->source_url }}" alt="{{ $boostPost->title ?: $boostPost->content }}" class="size-12 shrink-0 rounded-lg object-cover">
                                            @else
                                                <span class="flex size-12 shrink-0 items-center justify-center rounded-lg bg-fill-fv text-cap-s font-bold text-lab-sc">{{ strtoupper($boostPost->type->value[0] ?? 'P') }}</span>
                                            @endif
                                            <span class="min-w-0 flex-1">
                                                <strong class="block truncate text-par-s font-semibold text-lab-pr2">{{ $boostPost->title ?: str($boostPost->content)->limit(72) }}</strong>
                                                <span class="mt-1 block truncate text-cap-l text-lab-sc">
                                                    {{ $boostPost->type->label() }} · {{ number_format((int) $boostPost->views_count) }} views · {{ number_format((int) $boostPost->comments_count) }} comments
                                                </span>
                                            </span>
                                            @if($isPickerSelected)
                                                <span class="max-w-full shrink-0 rounded-full bg-brand-900 px-2 py-1 text-cap-s font-bold text-bg-pr">{{ __('business/ads.form.selected_post') }}</span>
                                            @endif
                                        </button>
                                    @empty
                                        <div class="rounded-xl border border-dashed border-bord-pr bg-fill-fv p-4 text-center text-par-s text-lab-sc">
                                            {{ __('business/ads.form.no_posts_available') }}
                                        </div>
                                    @endforelse
                                </div>

                                @if($boostPickerHasMore)
                                    <button type="button" wire:click="loadMoreBoostPosts" wire:loading.attr="disabled" wire:target="loadMoreBoostPosts" class="mt-3 w-full rounded-xl border border-bord-pr px-3 py-2.5 text-par-s font-semibold text-lab-pr2 transition hover:bg-fill-fv">
                                        {{ __('business/ads.form.load_more_posts') }}
                                    </button>
                                @endif
                            </div>
                        @endif

                        @if($boostPostSearch === '')
                            <div class="rounded-xl bg-fill-fv px-3 py-2 text-cap-l font-semibold text-lab-sc">
                                {{ __('business/ads.form.recent_posts') }}
                            </div>
                        @elseif($boostPostSearch !== '' && $boostablePosts->isEmpty())
                            <div class="rounded-xl border border-dashed border-bord-pr bg-fill-fv p-4 text-center text-par-s text-lab-sc">
                                {{ __('business/ads.form.no_matching_posts') }}
                            </div>
                        @endif
                    </div>

                    <div class="mb-5 space-y-3">
                        @php
                            $searching = filled($boostPostSearch) && mb_strlen(trim($boostPostSearch), 'UTF-8') >= 2;
                        @endphp

                        @if($searching)
                            <div wire:loading.delay wire:target="boostPostSearch" class="rounded-xl border border-bord-pr bg-fill-fv px-3 py-2 text-cap-l font-semibold text-lab-sc">
                                {{ __('business/ads.form.searching') }}...
                            </div>
                        @endif

                        @forelse($boostablePosts as $boostPost)
                            @php
                                $isSelected = (int) ($selectedSourcePost?->id ?? 0) === (int) $boostPost->id;
                                $media = $boostPost->media->first();
                            @endphp

                            <button
                                type="button"
                                wire:key="boost-post-{{ $boostPost->id }}"
                                wire:click="chooseBoostPost({{ $boostPost->id }})"
                                wire:loading.attr="disabled"
                                wire:target="chooseBoostPost"
                                class="flex w-full min-w-0 items-start gap-3 rounded-2xl border p-3 text-left transition hover:border-brand-900 hover:bg-fill-fv focus:outline-none focus:ring-2 focus:ring-brand-900 {{ $isSelected ? 'border-brand-900 bg-fill-qt' : 'border-bord-pr bg-bg-pr' }}"
                                aria-pressed="{{ $isSelected ? 'true' : 'false' }}"
                            >
                                @if($media && $media->source_url)
                                    <div class="h-16 w-16 shrink-0 overflow-hidden rounded-xl bg-fill-fv">
                                        @if($media->type->isVideo())
                                            <img src="{{ $media->thumbnail_url ?: $media->source_url }}" alt="{{ $boostPost->title ?: $boostPost->content }}" class="h-full w-full object-cover">
                                        @else
                                            <img src="{{ $media->source_url }}" alt="{{ $boostPost->title ?: $boostPost->content }}" class="h-full w-full object-cover">
                                        @endif
                                    </div>
                                @else
                                    <div class="flex h-16 w-16 shrink-0 items-center justify-center rounded-xl bg-fill-fv text-cap-s font-bold text-lab-sc">
                                        {{ strtoupper($boostPost->type->value[0] ?? 'P') }}
                                    </div>
                                @endif

                                <div class="min-w-0 flex-1">
                                    <div class="flex min-w-0 flex-wrap items-center justify-between gap-2">
                                        <span class="text-cap-l font-semibold text-lab-sc">{{ $boostPost->type->label() }}</span>
                                        @if($isSelected)
                                            <span class="max-w-full rounded-full bg-brand-900 px-2 py-1 text-cap-s font-bold text-bg-pr">
                                                {{ __('business/ads.form.selected_post') }}
                                            </span>
                                        @endif
                                    </div>

                                    <p class="mt-1 line-clamp-2 text-par-s font-semibold text-lab-pr2">
                                        {{ $boostPost->title ?: str($boostPost->content)->limit(90) }}
                                    </p>

                                    @if(filled($boostPost->content) && $boostPost->title && $boostPost->content !== $boostPost->title)
                                        <p class="mt-1 line-clamp-2 text-cap-l text-lab-sc">
                                            {{ str($boostPost->content)->limit(90) }}
                                        </p>
                                    @endif

                                    @if(filled($boostPost->created_at))
                                        <p class="mt-1 text-cap-l text-lab-sc">
                                            {{ $boostPost->created_at->getDate() }}
                                        </p>
                                    @endif
                                </div>
                            </button>
                        @empty
                            <div class="rounded-xl border border-dashed border-bord-pr bg-fill-fv p-4 text-center text-par-s text-lab-sc">
                                {{ __('business/ads.form.no_matching_posts') }}
                            </div>
                        @endforelse
                    </div>

                    @if($selectedSourcePost)
                        @php
                            $selectedMedia = $selectedSourcePost->media->first();
                        @endphp

                        <div class="rounded-2xl border border-bord-pr bg-fill-fv p-4">
                            <div class="mb-2 flex flex-wrap items-start justify-between gap-2">
                                <strong class="block text-par-s font-bold text-lab-pr2">{{ __('business/ads.form.selected_post') }}</strong>
                                <div class="flex max-w-full flex-wrap justify-end gap-2">
                                    <button type="button" wire:click="clearBoostPostSelection" class="rounded-lg border border-bord-pr bg-bg-pr px-2 py-1 text-cap-s font-semibold text-lab-sc transition hover:bg-fill-qt">
                                        {{ __('business/ads.form.clear_selection') }}
                                    </button>
                                    <button type="button" wire:click="clearBoostPostSearch" class="rounded-lg border border-bord-pr bg-bg-pr px-2 py-1 text-cap-s font-semibold text-lab-sc transition hover:bg-fill-qt">
                                        {{ __('business/ads.form.change_post') }}
                                    </button>
                                </div>
                            </div>

                            <div class="flex min-w-0 items-start gap-3">
                                @if($selectedMedia && $selectedMedia->source_url)
                                    <img src="{{ $selectedMedia->type->isVideo() ? ($selectedMedia->thumbnail_url ?: $selectedMedia->source_url) : $selectedMedia->source_url }}" alt="{{ $selectedSourcePost->title ?: $selectedSourcePost->content }}" class="h-16 w-16 rounded-xl object-cover">
                                @endif

                                <div class="min-w-0">
                                    <strong class="block text-par-s text-lab-pr2">{{ $selectedSourcePost->type->label() }}</strong>
                                    <p class="mt-1 line-clamp-3 text-par-s text-lab-sc">{{ $selectedSourcePost->title ?: $selectedSourcePost->content }}</p>
                                </div>
                            </div>
                        </div>
                    @endif

<x-ads.error field="formData.source_post_id" />
