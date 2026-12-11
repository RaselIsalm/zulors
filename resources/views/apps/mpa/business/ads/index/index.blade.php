@extends('businessLayout::index')

@section('pageContent')
    <div class="business-ads-page">
        @php
            $searchQuery = request('q');
            $currentSearch = is_string($searchQuery) ? trim($searchQuery) : '';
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
            $emptyIcon = $currentSearch !== '' ? 'search-lg' : ($primaryFilters[$type]['icon'] ?? $selectedMoreFilter['icon'] ?? 'grid-01');
            $emptyMessage = match (true) {
                $type === 'all' && $currentSearch !== '' => __('business/ads.empty.search', ['query' => $currentSearch]),
                $type === 'all' => __('No campaigns found'),
                $type === 'draft' && $currentSearch !== '' => __('business/ads.empty.draft_search', ['query' => $currentSearch]),
                $type === 'draft' => __('No saved drafts found'),
                $type === 'review' => __('business/ads.empty.in_review'),
                $type === 'attention' => __('business/ads.empty.attention'),
                $type === 'deleted' => __('business/ads.empty.recently_deleted'),
                default => __('business/ads.empty.status', ['status' => mb_strtolower($primaryFilters[$type]['label'] ?? $moreFilters[$type]['label'] ?? __('Campaign'))]),
            };
            $filterUrl = function (string $filter) use ($currentSearch) {
                $query = ['type' => $filter];
                if ($currentSearch !== '') $query['q'] = $currentSearch;
                return route('business.ads.index', $query);
            };
        @endphp

        <div class="business-ads-header">
            <x-page-title :titleText="$type === 'draft' ? __('Saved Drafts') : __('Campaigns')" />
            @include('business::ads.parts.create-draft', ['withIcon' => true])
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
                        <span class="campaign-control-icon"><x-ui-icon :name="$option['icon']" type="line" aria-hidden="true" /></span>
                        <span class="campaign-filter-label">{{ $option['label'] }}</span>
                        <span class="campaign-filter-count" data-campaign-count-for="{{ $filter }}">{{ number_format($campaignCounts[$filter]) }}</span>
                    </a>
                @endforeach
            </nav>

            <div class="campaign-more-filter">
                <button type="button" class="campaign-filter-more{{ $selectedMoreFilter ? ' is-active' : '' }}"
                    aria-haspopup="dialog" aria-expanded="false" aria-controls="campaign-status-dialog"
                    aria-label="{{ $selectedMoreFilter ? __('More statuses: :status', ['status' => $selectedMoreFilter['label']]) : __('More statuses') }}"
                    data-campaign-status-trigger>
                    <span class="campaign-control-icon"><x-ui-icon :name="$selectedMoreFilter['icon'] ?? 'filter'" type="line" aria-hidden="true" /></span>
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

                        <nav class="campaign-status-options" aria-label="{{ __('Choose campaign status') }}">
                            @foreach($moreFilters as $filter => $option)
                                <a class="campaign-status-option" href="{{ $filterUrl($filter) }}"
                                    @if($type === $filter) aria-current="page" @endif>
                                    <span class="campaign-control-icon"><x-ui-icon :name="$option['icon']" type="line" aria-hidden="true" /></span>
                                    <span class="campaign-status-label">{{ $option['label'] }}</span>
                                    <span class="campaign-status-count" data-campaign-count-for="{{ $filter }}">{{ number_format($campaignCounts[$filter]) }}</span>
                                    @if($type === $filter)
                                        <x-ui-icon name="check-circle" type="line" aria-hidden="true" class="campaign-status-check" />
                                    @endif
                                </a>
                            @endforeach
                        </nav>
                    </div>
                </dialog>
            </div>
        </div>

        <form method="GET" action="{{ route('business.ads.index') }}" class="campaign-search">
            <input type="hidden" name="type" value="{{ $type }}">
            <input type="search" name="q" value="{{ $currentSearch }}" maxlength="120" aria-label="{{ __('Campaign name or ID') }}" placeholder="{{ __('Campaign name or ID') }}">
            <button type="submit" class="ad-button"><x-ui-icon name="search-lg" type="solid" aria-hidden="true" /><span>{{ __('Search') }}</span></button>
        </form>

        @if($adsList->isEmpty())
            <div class="business-ads-empty">
                <span class="business-ads-empty-icon"><x-ui-icon :name="$emptyIcon" :type="$currentSearch !== '' ? 'solid' : 'line'" aria-hidden="true" /></span>
                <strong>{{ $emptyMessage }}</strong>
                @if($currentSearch !== '' && ! in_array($type, ['all', 'draft'], true))
                    <p class="campaign-empty-search">{{ __('business/ads.empty.search_context', ['query' => $currentSearch]) }}</p>
                @endif
                @if($currentSearch !== '')
                    <a href="{{ route('business.ads.index', ['type' => $type]) }}" class="ad-button" data-campaign-clear-search>
                        <x-ui-icon name="x-close" type="line" aria-hidden="true" />{{ __('business/ads.empty.clear_search') }}
                    </a>
                @elseif($type === 'all' && $adsList->total() === 0)
                    <p>{{ __('business/ads.empty.get_started') }}</p>
                    @include('business::ads.parts.create-draft', ['withIcon' => true])
                @endif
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
                        $status = $deleted ? __('Recently deleted') : $ad->campaign_status->label();
                        $statusFilter = match ($ad->campaign_status->value) {
                            'in_review' => 'review',
                            'needs_attention' => 'attention',
                            default => $ad->campaign_status->value,
                        };
                        $statusIcon = $deleted ? $moreFilters['deleted']['icon'] : ($primaryFilters[$statusFilter]['icon'] ?? $moreFilters[$statusFilter]['icon'] ?? 'flag-02');
                    @endphp
                    <div class="campaign-row" role="row" data-campaign-row="{{ $ad->id }}">
                        <div role="cell" class="campaign-label">
                            <span class="campaign-art" aria-hidden="true">
                                <x-ui-icon :name="$icon" type="line" />
                                @if($thumbnail)
                                    <img src="{{ $thumbnail }}" alt="" width="44" height="44" loading="lazy" decoding="async"
                                        onerror="this.hidden = true">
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
                        <div role="cell" class="campaign-row-state">
                            <span class="campaign-status"><x-ui-icon :name="$statusIcon" type="line" aria-hidden="true" />{{ $status }}</span>
                            @if($ad->campaign_status === \App\Enums\Ad\CampaignStatus::NEEDS_ATTENTION)
                                <small>{{ $ad->rejection_reason ?? ($ad->pause_reason ? __('business/ads.pause_reasons.'.$ad->pause_reason) : '') }}</small>
                            @elseif($draft && in_array($uploadStatus, ['uploading', 'processing', 'failed', 'cancelled'], true))
                                <small>{{ in_array($uploadStatus, ['failed', 'cancelled'], true) ? __('Upload needs attention') : __('Preparing media') }}</small>
                            @endif
                            @if($ad->pending_updates_count)<small>{{ __('Update in review') }}</small>@endif
                            @if($ad->working_updates_count)<small>{{ __('Unpublished changes') }}</small>@endif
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
                                    <button type="submit" class="ad-button"><x-ui-icon name="refresh-cw-04" type="line" aria-hidden="true" />{{ __('Restore') }}</button>
                                </form>
                            @else
                            <a href="{{ $draft || $ad->approval->isRejected() ? $edit : $show }}" class="ad-button campaign-continue"
                                @if($draft) data-campaign-name="{{ $ad->campaign_label }}" @endif>
                                <x-ui-icon :name="$draft || $ad->approval->isRejected() ? 'edit-03' : 'arrow-up-right'" type="line" aria-hidden="true" />
                                {{ $draft ? __('Continue') : ($ad->approval->isRejected() ? __('Fix & resubmit') : __('View results')) }}
                            </a>
                            <button type="button" class="ad-button campaign-more" x-ref="trigger" aria-haspopup="dialog"
                                aria-controls="campaign-actions-{{ $ad->id }}" aria-label="{{ __('More actions for :campaign', ['campaign' => $ad->campaign_label]) }}"
                                x-on:click="panel = 'actions'; $refs.dialog.showModal()"><x-ui-icon name="dots-horizontal" type="solid" aria-hidden="true" /></button>
                            <dialog class="campaign-dialog" id="campaign-actions-{{ $ad->id }}" x-ref="dialog"
                                aria-labelledby="campaign-actions-title-{{ $ad->id }}"
                                x-on:click.self="$refs.dialog.close()" x-on:close="$refs.trigger.focus({ preventScroll: true })">
                                <div class="campaign-dialog-panel">
                                    <header class="campaign-dialog-header">
                                        <span class="campaign-art" aria-hidden="true"><x-ui-icon :name="$icon" type="line" /></span>
                                        <button type="button" class="campaign-dialog-close" x-ref="close" x-on:click="$refs.dialog.close()"
                                            aria-label="{{ __('labels.close') }}" autofocus><x-ui-icon name="x-close" type="line" aria-hidden="true" /></button>
                                    </header>
                                    <h2 id="campaign-actions-title-{{ $ad->id }}">{{ $ad->campaign_label }}</h2>
                                    <div class="campaign-dialog-options" x-show="panel === 'actions'">
                                        <form method="POST" action="{{ route('business.ads.duplicate', $ad) }}">
                                            @csrf
                                            <input type="hidden" name="creation_token" value="{{ Illuminate\Support\Str::uuid() }}">
                                            <button type="submit" class="campaign-option"><span style="display:grid;width:20px;height:20px;flex:none"><x-ui-icon name="copy-06" type="line" /></span>{{ __('Duplicate') }}</button>
                                        </form>
                                        @if($editableDraft)
                                            <button type="button" class="campaign-option" x-on:click="panel = 'rename'; $nextTick(() => requestAnimationFrame(() => { if ($refs.dialog.open && panel === 'rename') $refs.name.focus() }))">
                                                <span style="display:grid;width:20px;height:20px;flex:none"><x-ui-icon name="edit-03" type="line" /></span>{{ __('Rename') }}
                                            </button>
                                            <button type="button" class="campaign-option campaign-delete"
                                                x-on:click="panel = 'delete'; $nextTick(() => requestAnimationFrame(() => { if ($refs.dialog.open && panel === 'delete') $refs.cancelDelete.focus() }))">
                                                <span style="display:grid;width:20px;height:20px;flex:none"><x-ui-icon name="trash-04" type="line" /></span>{{ __('Delete') }}
                                            </button>
                                        @endif
                                        @if(! $draft)
                                            @if(\App\Services\Ad\FixedViewCampaignBudget::usesPartialFunding($ad) && \App\Services\Ad\FixedViewCampaignBudget::canResume($ad))
                                                <form method="POST" action="{{ route('business.ads.publish', $ad) }}">
                                                    @csrf
                                                    <button type="submit" class="campaign-option"><x-ui-icon name="eye" type="line" aria-hidden="true" />{{ __('Resume') }}</button>
                                                </form>
                                            @endif
                                            @if(config('ads.campaign_revisions_enabled') && $ad->approval->isApproved() && ! $ad->working_updates_count)
                                                <form method="POST" action="{{ route('business.ads.revisions.start', $ad) }}">
                                                    @csrf
                                                    <button type="submit" class="campaign-option"><x-ui-icon name="edit-03" type="line" aria-hidden="true" />{{ __('Edit') }}</button>
                                                </form>
                                            @else
                                                <a href="{{ $edit }}" class="campaign-option"><x-ui-icon name="edit-03" type="line" aria-hidden="true" />{{ __('Edit') }}</a>
                                            @endif
                                            <form method="POST" action="{{ $ad->archived_at ? route('business.ads.archive.restore', [$ad, ...request()->only('type', 'q', 'page')]) : route('business.ads.archive', [$ad, ...request()->only('type', 'q', 'page')]) }}" data-campaign-list-action>
                                                @csrf
                                                <button type="submit" class="campaign-option"><x-ui-icon :name="$ad->archived_at ? 'refresh-cw-04' : 'file-attachment-05'" type="line" aria-hidden="true" />{{ $ad->archived_at ? __('Restore') : __('Archive') }}</button>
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
