@extends('businessLayout::index')

@section('pageContent')
    <div class="business-ads-page">
        @php
            $searchQuery = request('q');
            $currentSearch = is_string($searchQuery) ? $searchQuery : '';
            $primaryFilters = [
                'all' => ['label' => __('All Campaigns'), 'icon' => 'grid-01'],
                'active' => ['label' => __('Active'), 'icon' => 'play'],
                'draft' => ['label' => __('Drafts'), 'icon' => 'edit-03'],
                'review' => ['label' => __('In Review'), 'icon' => 'flag-02'],
                'archived' => ['label' => __('Archived'), 'icon' => 'file-attachment-05'],
            ];
            $moreFilters = [
                'scheduled' => ['label' => __('Scheduled'), 'icon' => 'calendar-01'],
                'paused' => ['label' => __('Paused'), 'icon' => 'pause'],
                'completed' => ['label' => __('Completed'), 'icon' => 'check-circle'],
                'attention' => ['label' => __('Needs attention'), 'icon' => 'alert-triangle'],
                'deleted' => ['label' => __('Recently deleted'), 'icon' => 'trash-04'],
            ];
            $selectedMoreFilter = $moreFilters[$type] ?? null;
            $filterUrl = function (string $filter) use ($currentSearch) {
                $query = ['type' => $filter];
                if ($currentSearch !== '') $query['q'] = $currentSearch;
                return route('business.ads.index', $query);
            };
        @endphp

        <div class="business-ads-header">
            <x-page-title :titleText="$type === 'draft' ? __('Saved Drafts') : __('Campaigns')" />
            @include('business::ads.parts.create-draft')
        </div>

        <p class="ad-notice" data-campaign-action-feedback role="status" @unless(session('campaign-action')) hidden @endunless>{{ session('campaign-action') }}</p>
        <div class="business-ads-filterbar">
            <nav class="business-ads-tabs" aria-label="{{ __('Campaign filters') }}">
                @foreach($primaryFilters as $filter => $option)
                    @php
                        $activeFilter = $type === $filter;
                    @endphp
                    <a class="campaign-filter-tab{{ $activeFilter ? ' is-active' : '' }}" href="{{ $filterUrl($filter) }}"
                        @if($activeFilter) aria-current="page" @endif>
                        <x-ui-icon :name="$option['icon']" type="line" aria-hidden="true" />
                        <span>{{ $filter === 'draft' ? $option['label'].' ('.$draftCount.')' : $option['label'] }}</span>
                    </a>
                @endforeach
            </nav>

            <div class="campaign-more-filter">
                <button type="button" class="campaign-filter-more{{ $selectedMoreFilter ? ' is-active' : '' }}"
                    aria-haspopup="dialog" aria-expanded="false" aria-controls="campaign-status-dialog"
                    aria-label="{{ $selectedMoreFilter ? __('More statuses: :status', ['status' => $selectedMoreFilter['label']]) : __('More statuses') }}"
                    data-campaign-status-trigger>
                    <x-ui-icon :name="$selectedMoreFilter['icon'] ?? 'filter'" type="line" aria-hidden="true" />
                    <span>{{ $selectedMoreFilter['label'] ?? __('More statuses') }}</span>
                    <x-ui-icon name="chevron-right" type="line" aria-hidden="true" class="campaign-filter-chevron" />
                </button>

                <dialog id="campaign-status-dialog" class="campaign-status-dialog" aria-labelledby="campaign-status-title" data-campaign-status-dialog>
                    <div class="campaign-status-panel">
                        <header class="campaign-status-header">
                            <h2 id="campaign-status-title">{{ __('More statuses') }}</h2>
                            <button type="button" class="campaign-status-close" aria-label="{{ __('Close') }}" data-campaign-status-close>
                                <x-ui-icon name="x-close" type="line" aria-hidden="true" />
                            </button>
                        </header>

                        <form method="GET" action="{{ route('business.ads.index') }}" class="campaign-status-form" data-campaign-status-form>
                            <input type="hidden" name="q" value="{{ $currentSearch }}">
                            <fieldset>
                                <legend class="sr-only">{{ __('Choose campaign status') }}</legend>
                                @foreach($moreFilters as $filter => $option)
                                    <label class="campaign-status-option{{ $type === $filter ? ' is-selected' : '' }}">
                                        <input class="campaign-status-radio" type="radio" name="type" value="{{ $filter }}"
                                            @checked($type === $filter) data-campaign-filter-radio data-label="{{ $option['label'] }}">
                                        <x-ui-icon :name="$option['icon']" type="line" aria-hidden="true" />
                                        <span>{{ $option['label'] }}</span>
                                        <x-ui-icon name="check-circle" type="line" aria-hidden="true" class="campaign-status-check" />
                                    </label>
                                @endforeach
                            </fieldset>
                            <noscript><button type="submit" class="ad-button">{{ __('Apply filter') }}</button></noscript>
                        </form>
                    </div>
                </dialog>
            </div>
        </div>

        <form method="GET" action="{{ route('business.ads.index') }}" class="campaign-search">
            <input type="hidden" name="type" value="{{ $type }}">
            <input type="search" name="q" value="{{ is_string(request('q')) ? request('q') : '' }}" maxlength="120" aria-label="{{ __('Campaign name or ID') }}" placeholder="{{ __('Campaign name or ID') }}">
            <button type="submit" class="ad-button">{{ __('Search') }}</button>
        </form>

        @if($adsList->isEmpty())
            <div class="business-ads-empty">
                <strong>{{ $type === 'draft' ? __('No saved drafts found') : __('No campaigns found') }}</strong>
            </div>
        @else
            <div class="campaign-table" role="table" aria-label="{{ __('Campaigns') }}">
                <div class="campaign-row campaign-table-heading" role="row">
                    <span role="columnheader">{{ __('Campaign') }}</span>
                    <span role="columnheader">{{ __('Status') }}</span>
                    <span role="columnheader">{{ __('Last edited') }}</span>
                    <span role="columnheader">{{ __('Actions') }}</span>
                </div>
                @foreach($adsList as $ad)
                    @php
                        $draft = $ad->status === \App\Enums\Ad\AdStatus::DRAFT;
                        $deleted = (bool) $ad->draft_deleted_at;
                        $editableDraft = $draft && ! $deleted && ! $ad->creative_submitted_at;
                        $edit = route('business.ads.edit', $ad->id);
                        $show = $draft ? $edit : route('business.ads.show', $ad->id);
                        $objective = data_get($ad->builder_payload, 'form.objective', $ad->objective);
                        $icon = match ($objective) {
                            'traffic' => 'cursor-02',
                            'message' => 'message-chat-circle',
                            'booking' => 'calendar-01',
                            'offer' => 'tag-03',
                            'awareness' => 'announcement-03',
                            default => 'announcement-03',
                        };
                        $thumbnail = $ad->campaign_thumbnail_url;
                        $uploadStatus = $ad->creativePublication?->status;
                        $status = match (true) {
                            $deleted => __('Recently deleted'),
                            (bool) $ad->archived_at => __('Archived'),
                            (bool) $ad->promoted_product_id && ! $ad->isSourceAvailable() => __('Product unavailable'),
                            $ad->pause_reason === 'product_unavailable' => __('Ready to resume'),
                            in_array($uploadStatus, ['failed', 'cancelled'], true) => __('Upload needs attention'),
                            (bool) $ad->creative_submitted_at && in_array($uploadStatus, ['uploading', 'processing', 'ready'], true) => __('Preparing media'),
                            $draft && $uploadStatus === 'processing' => __('Draft · Processing media'),
                            $draft => __('Draft'),
                            $ad->approval->isRejected() => __('Rejected'),
                            $ad->status->isPaused() && $ad->pause_reason === 'insufficient_funds' => __('Needs funds'),
                            $ad->pause_reason === 'schedule_expired' => __('Ended'),
                            in_array($ad->pause_reason, ['delivery_unavailable', 'unsupported_currency'], true) => __('Needs attention'),
                            $ad->approval->isPending() => __('In Review'),
                            $ad->status->isPublished() && $ad->end_at?->isPast() => __('Ended'),
                            $ad->status->isPublished() && $ad->start_at?->isFuture() => __('Scheduled'),
                            $ad->status->isPublished() && $ad->spent_budget >= $ad->total_budget => __('Budget spent'),
                            $ad->status->isPublished() => __('Active'),
                            default => $ad->status->label(),
                        };
                    @endphp
                    <div class="campaign-row" role="row" data-campaign-row="{{ $ad->id }}">
                        <div role="cell" class="campaign-label">
                            <span class="campaign-art" aria-hidden="true" style="display:grid;width:44px;height:44px;min-width:44px;min-height:44px;flex:0 0 44px;place-items:center;overflow:hidden">
                                <span style="display:grid;grid-area:1/1;width:20px;height:20px;min-width:20px;min-height:20px">
                                    <x-ui-icon :name="$icon" type="line" style="display:block;width:20px;height:20px;min-width:20px;min-height:20px;max-width:20px;max-height:20px" />
                                </span>
                                @if($thumbnail)
                                    <img src="{{ $thumbnail }}" alt="" width="44" height="44" loading="lazy" decoding="async"
                                        style="grid-area:1/1;width:44px;height:44px;min-width:44px;min-height:44px;object-fit:cover" onerror="this.hidden = true">
                                @endif
                            </span>
                            <div>
                                @if($deleted)
                                    <strong>{{ $ad->campaign_label }}</strong>
                                @else
                                    <a href="{{ $show }}" class="font-semibold">{{ $ad->campaign_label }}</a>
                                @endif
                                <small>#{{ $ad->id }}</small>
                            </div>
                        </div>
                        <div role="cell">
                            <span class="campaign-status">{{ $status }}</span>
                            @if($ad->pending_updates_count)<small>{{ __('Update in review') }}</small>@endif
                            @if($ad->working_updates_count)<small>{{ __('Unpublished changes') }}</small>@endif
                            @if($draft && ! $ad->creative_submitted_at)
                                <small>{{ __('business/ads.builder.step_of', ['step' => $ad->current_step, 'total' => 6]) }}</small>
                            @endif
                        </div>
                        <div role="cell" class="campaign-time">
                            @unless($draft)
                                <small>{{ $ad->formatted_spent_budget }} / {{ $ad->formatted_total_budget }}</small>
                                <small>{{ __('Views') }} {{ $ad->formatted_views_count }}</small>
                            @endunless
                            @if($ad->last_edited_at)
                                <time datetime="{{ $ad->last_edited_at->toIso8601String() }}" title="{{ $ad->last_edited_at->toDayDateTimeString() }}">{{ $ad->last_edited_at->diffForHumans() }}</time>
                            @else
                                {{ $ad->created_at->getFormatted() }}
                            @endif
                        </div>
                        <div role="cell" class="campaign-actions" x-data="{ panel: 'actions' }">
                            @if($deleted)
                                <form method="POST" action="{{ route('business.ads.drafts.restore', [$ad, ...request()->only('type', 'q', 'page')]) }}" data-campaign-list-action>
                                    @csrf
                                    <button type="submit" class="ad-button">{{ __('Restore') }}</button>
                                </form>
                            @else
                            <a href="{{ $draft || $ad->approval->isRejected() ? $edit : $show }}" class="ad-button campaign-continue"
                                @if($draft) data-campaign-name="{{ $ad->campaign_label }}"
                                    @unless($ad->creative_submitted_at)
                                        data-campaign-step="{{ __('business/ads.builder.step_of', ['step' => $ad->current_step, 'total' => 6]) }}"
                                    @endunless
                                @endif>{{ $draft ? __('Continue') : ($ad->approval->isRejected() ? __('Fix & resubmit') : __('View results')) }}</a>
                            <button type="button" class="ad-button campaign-more" x-ref="trigger" aria-haspopup="dialog"
                                aria-controls="campaign-actions-{{ $ad->id }}" aria-label="{{ __('More actions for :campaign', ['campaign' => $ad->campaign_label]) }}"
                                x-on:click="panel = 'actions'; $refs.dialog.showModal()"><span aria-hidden="true">⋯</span></button>
                            <dialog class="campaign-dialog" style="inset:0;margin:auto;width:min(calc(100% - 32px), 400px)" id="campaign-actions-{{ $ad->id }}" x-ref="dialog"
                                aria-labelledby="campaign-actions-title-{{ $ad->id }}"
                                x-on:click.self="$refs.dialog.close()" x-on:close="$refs.trigger.focus({ preventScroll: true })">
                                <div class="campaign-dialog-panel">
                                    <header class="campaign-dialog-header">
                                        <span class="campaign-art" aria-hidden="true" style="display:grid;width:44px;height:44px;place-items:center;overflow:hidden"><span style="width:20px;height:20px"><x-ui-icon :name="$icon" type="line" /></span></span>
                                        <button type="button" class="campaign-dialog-close" x-ref="close" x-on:click="$refs.dialog.close()"
                                            aria-label="{{ __('labels.close') }}" autofocus><span aria-hidden="true">×</span></button>
                                    </header>
                                    <h2 id="campaign-actions-title-{{ $ad->id }}">{{ $ad->campaign_label }}</h2>
                                    <div class="campaign-dialog-options" x-show="panel === 'actions'">
                                        <form method="POST" action="{{ route('business.ads.duplicate', $ad) }}">
                                            @csrf
                                            <input type="hidden" name="creation_token" value="{{ Illuminate\Support\Str::uuid() }}">
                                            <button type="submit" class="campaign-option"><span style="display:grid;width:20px;height:20px;flex:none"><x-ui-icon name="copy-06" type="line" /></span>{{ __('Duplicate') }}</button>
                                        </form>
                                        @if($editableDraft)
                                            <button type="button" class="campaign-option" x-on:click="panel = 'rename'; $nextTick(() => $refs.name.focus())">
                                                <span style="display:grid;width:20px;height:20px;flex:none"><x-ui-icon name="edit-03" type="line" /></span>{{ __('Rename') }}
                                            </button>
                                            <button type="button" class="campaign-option campaign-delete"
                                                x-on:click="panel = 'delete'; $nextTick(() => $refs.cancelDelete.focus())">
                                                <span style="display:grid;width:20px;height:20px;flex:none"><x-ui-icon name="trash-04" type="line" /></span>{{ __('Delete') }}
                                            </button>
                                        @endif
                                        @if(! $draft)
                                            @if(config('ads.campaign_revisions_enabled') && $ad->approval->isApproved() && ! $ad->working_updates_count)
                                                <form method="POST" action="{{ route('business.ads.revisions.start', $ad) }}">
                                                    @csrf
                                                    <button type="submit" class="campaign-option">{{ __('Edit') }}</button>
                                                </form>
                                            @else
                                                <a href="{{ $edit }}" class="campaign-option">{{ __('Edit') }}</a>
                                            @endif
                                            <form method="POST" action="{{ $ad->archived_at ? route('business.ads.archive.restore', [$ad, ...request()->only('type', 'q', 'page')]) : route('business.ads.archive', [$ad, ...request()->only('type', 'q', 'page')]) }}" data-campaign-list-action>
                                                @csrf
                                                <button type="submit" class="campaign-option">{{ $ad->archived_at ? __('Restore') : __('Archive') }}</button>
                                            </form>
                                        @endif
                                    </div>
                                    @if($editableDraft)
                                        <form class="campaign-dialog-form" method="POST" data-campaign-list-action action="{{ route('business.ads.drafts.rename', [$ad, ...request()->only('type', 'q', 'page')]) }}"
                                            x-cloak x-show="panel === 'rename'">
                                            @csrf
                                            <label for="campaign-name-{{ $ad->id }}">{{ __('Campaign name') }}</label>
                                            <input class="ad-button" id="campaign-name-{{ $ad->id }}" name="campaign_name" x-ref="name"
                                                value="{{ $ad->campaign_name ?: $ad->campaign_label }}" maxlength="120">
                                            <div class="campaign-dialog-footer">
                                                <button type="button" class="ad-button" x-on:click="panel = 'actions'; $refs.close.focus()">{{ __('labels.cancel_button') }}</button>
                                                <button type="submit" class="ad-button">{{ __('Rename') }}</button>
                                            </div>
                                        </form>
                                        <form class="campaign-dialog-form" method="POST" data-campaign-list-action action="{{ route('business.ads.destroy', [$ad, ...request()->only('type', 'q', 'page')]) }}"
                                            x-cloak x-show="panel === 'delete'">
                                            @csrf
                                            <p>{{ __('Move this campaign draft to Recently deleted? You can restore it within seven days.') }}</p>
                                            <div class="campaign-dialog-footer">
                                                <button type="button" class="ad-button" x-ref="cancelDelete" x-on:click="panel = 'actions'; $refs.close.focus()">{{ __('labels.cancel_button') }}</button>
                                                <button type="submit" class="ad-button campaign-delete">{{ __('labels.delete_button') }}</button>
                                            </div>
                                        </form>
                                    @endif
                                </div>
                            </dialog>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>

            <div class="business-ads-pagination">
                {{ $adsList->onEachSide(1)->withQueryString()->links('pagination.index') }}
            </div>
        @endif
    </div>
@endsection
