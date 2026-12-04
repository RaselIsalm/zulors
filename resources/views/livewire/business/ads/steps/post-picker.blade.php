@php
    $postIcons = ['text' => 'file-02', 'image' => 'image-05', 'video' => 'film-02', 'gif' => 'play'];
@endphp

<div class="ad-post-picker" x-data="adPostPicker" x-bind:data-ad-removing-post="removing"
    x-effect="syncPicker(Boolean(pendingAction), visibleStep, $wire.formData.source_type)">
    <div class="ad-post-slot" wire:key="ad-post-slot">
        @if($selectedBoostPost)
            <div class="ad-post-card" data-ad-selected-post x-show="!removing">
                <span class="ad-post-thumb">
                    <x-ads.icon :name="$postIcons[$selectedBoostPost['type']]" type="line" />
                    @if($selectedBoostPost['thumbnail'])
                        <img src="{{ $selectedBoostPost['thumbnail'] }}" alt="" decoding="async" x-on:error="$el.hidden = true">
                    @endif
                </span>
                <div class="ad-post-copy">
                    <span class="ad-post-meta">{{ __('business/ads.form.selected_post') }}</span>
                    <strong>{{ $selectedBoostPost['title'] }}</strong>
                    <span class="ad-post-meta">{{ implode(' · ', array_filter([$selectedBoostPost['label'], $selectedBoostPost['date'], $selectedBoostPost['views']])) }}</span>
                </div>
                <div class="ad-post-actions">
                    <button type="button" class="ad-button" data-ad-post-trigger aria-haspopup="dialog" aria-controls="ad-post-dialog"
                        x-on:click="openPicker(Boolean(pendingAction))" x-bind:disabled="removing"
                        @error('formData.source_post_id') aria-invalid="true" aria-describedby="ad-source-post-error" @enderror>
                        <x-ads.icon name="refresh-cw-04" type="line" />
                        {{ __('business/ads.form.replace_post') }}
                    </button>
                    <button type="button" class="ad-button ad-post-icon-button" aria-label="{{ __('business/ads.form.remove_post') }}"
                        title="{{ __('business/ads.form.remove_post') }}" x-on:click="removePost()"
                        x-bind:aria-busy="removing" x-bind:disabled="removing || Boolean(pendingAction)">
                        <x-ads.icon name="x-close" type="line" />
                    </button>
                </div>
            </div>
            <p x-show="removing" x-cloak class="ad-help" role="status">{{ __('business/ads.builder.removing_post') }}</p>
        @else
            <button type="button" class="ad-choice ad-post-trigger" data-ad-post-trigger aria-haspopup="dialog" aria-controls="ad-post-dialog"
                x-on:click="openPicker(Boolean(pendingAction))"
                @error('formData.source_post_id') aria-invalid="true" aria-describedby="ad-source-post-error" @enderror>
                <x-ads.icon name="file-02" type="line" class="ad-choice-icon" />
                <span class="ad-choice-text"><strong>{{ __('business/ads.form.select_a_post') }}</strong>
                    <small>{{ __('business/ads.form.browse_all_posts_helper') }}</small>
                </span>
                <x-ads.icon name="chevron-right" type="line" class="ad-post-chevron" />
            </button>
        @endif
    </div>
    <p class="ad-error" role="alert" x-show="removeError" x-cloak>{{ __('business/ads.builder.action_retry') }}</p>
    @error('formData.source_post_id')
        <p class="ad-error" id="ad-source-post-error" role="alert">{{ $message }}</p>
    @enderror

    <dialog id="ad-post-dialog" class="ad-post-dialog" aria-labelledby="ad-post-dialog-title"
        wire:ignore x-ref="dialog" x-on:click.self="closePicker()"
        x-on:close="pickerClosed()" x-on:cancel.prevent="closePicker()" x-on:keydown.escape.stop.prevent="closePicker()">
        <div class="ad-post-panel">
            <div class="ad-post-header">
                <span class="ad-picker-badge"><x-ads.icon name="file-02" type="line" /></span>
                <div class="ad-post-heading">
                    <h3 id="ad-post-dialog-title" tabindex="-1" x-ref="title">{{ __('business/ads.form.all_posts') }}</h3>
                    <p>{{ __('business/ads.form.source_post_helper') }}</p>
                </div>
                <button type="button" class="ad-button ad-post-icon-button" aria-label="{{ __('business/ads.form.close_picker') }}"
                    x-on:click="closePicker()" x-bind:disabled="pendingPost !== null">
                    <x-ads.icon name="x-close" type="line" />
                </button>
            </div>
            <div class="ad-post-filters">
                <div class="ad-post-search">
                    <input type="search" maxlength="160" x-ref="search" x-bind:value="search" x-bind:disabled="waitingForStep || pendingPost !== null"
                        x-on:input="updateSearch($event.target.value)" x-on:keydown.enter.prevent
                        aria-label="{{ __('business/ads.form.search_posts') }}" placeholder="{{ __('business/ads.form.search_posts_placeholder') }}">
                    <button type="button" class="ad-post-icon-button" aria-label="{{ __('business/ads.form.clear_search') }}"
                        x-show="search" x-bind:disabled="waitingForStep || pendingPost !== null"
                        x-on:click="updateSearch('', 0); $refs.search.focus()">
                        <x-ads.icon name="x-close" type="line" />
                    </button>
                </div>
                <select aria-label="{{ __('business/ads.form.sort_posts') }}" x-model="sort"
                    x-on:change="refreshPosts()" x-bind:disabled="pendingPost !== null">
                    <option value="recent">{{ __('business/ads.form.sort_recent') }}</option>
                    <option value="views">{{ __('business/ads.form.sort_views') }}</option>
                </select>
                <select aria-label="{{ __('Filter by post type') }}" x-model="type"
                    x-on:change="refreshPosts()" x-bind:disabled="pendingPost !== null">
                    <option value="">{{ __('All post types') }}</option>
                    @foreach(array_keys($postIcons) as $postType)
                        <option value="{{ $postType }}">{{ __('labels.'.$postType) }}</option>
                    @endforeach
                </select>
            </div>

            <div class="ad-post-results" x-ref="results" x-bind:aria-busy="loading">
                <template x-for="post in posts" :key="post.id">
                    <button type="button" class="ad-post-result" data-ad-post-result x-on:click="selectPost(post)"
                        x-bind:aria-pressed="String(Number($wire.formData.source_post_id) === post.id)"
                        x-bind:aria-busy="pendingPost === post.id" x-bind:disabled="pendingPost !== null">
                        <span class="ad-post-thumb">
                            @foreach($postIcons as $type => $icon)
                                <x-ads.icon :name="$icon" type="line" data-post-type="{{ $type }}" x-show="post.type === $el.dataset.postType" />
                            @endforeach
                            <template x-if="post.thumbnail">
                                <img x-bind:src="post.thumbnail" alt="" loading="lazy" decoding="async" x-on:error="$el.hidden = true">
                            </template>
                        </span>
                        <span class="ad-post-copy">
                            <strong x-text="post.title"></strong>
                            <span class="ad-post-meta" x-text="[post.label, post.date, post.views].filter(Boolean).join(' · ')"></span>
                        </span>
                        <span class="ad-post-spinner" aria-hidden="true" x-show="pendingPost === post.id"></span>
                        <x-ads.icon name="check-circle" type="line" class="ad-post-check"
                            x-show="pendingPost !== post.id && Number($wire.formData.source_post_id) === post.id" />
                    </button>
                </template>

                <p class="ad-post-status" x-show="loading" x-cloak>
                    <span class="ad-post-spinner" aria-hidden="true"></span>
                    {{ __('business/ads.form.loading_posts') }}
                </p>
                <div class="ad-post-status" x-show="browsingError" x-cloak>
                    <p role="alert">{{ __('business/ads.form.posts_load_error') }}</p>
                    <button type="button" class="ad-button" x-on:click="loadMore()">{{ __('business/ads.form.retry_posts') }}</button>
                </div>
                <p class="ad-post-status" x-show="!loading && !browsingError && !posts.length && !search.trim()" x-cloak>{{ __('business/ads.form.no_posts_available') }}</p>
                <p class="ad-post-status" x-show="!loading && !browsingError && !posts.length && search.trim()" x-cloak>{{ __('business/ads.form.no_matching_posts') }}</p>
                <button type="button" class="ad-button ad-post-more" x-show="hasMore && !browsingError"
                    x-bind:disabled="loading || pendingPost !== null" x-on:click="loadMore()" x-cloak>{{ __('business/ads.form.load_more_posts') }}</button>
            </div>
            <div class="ad-post-feedback" aria-live="polite">
                <span x-show="pendingPost !== null" x-cloak>{{ __('business/ads.form.attaching_post') }}</span>
                <span class="ad-error" x-show="selectionError === 'unavailable'" x-cloak>{{ __('business/ads.form.post_unavailable') }}</span>
                <span class="ad-error" x-show="selectionError === 'retry'" x-cloak>{{ __('business/ads.builder.action_retry') }}</span>
            </div>
        </div>
    </dialog>
</div>
