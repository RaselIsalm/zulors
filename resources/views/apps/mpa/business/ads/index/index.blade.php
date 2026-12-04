@extends('businessLayout::index')

@section('pageContent')
    <div class="business-ads-page">
        <div class="business-ads-header">
            <x-page-title :titleText="$type === 'draft' ? __('Saved Drafts') : __('Campaigns')" />
            @include('business::ads.parts.create-draft')
        </div>

        <div class="business-ads-tabs">
            <x-tabs.tabs>
                @foreach(['all' => __('All Campaigns'), 'active' => __('Active'), 'draft' => __('Drafts').' ('.$draftCount.')', 'review' => __('In Review'), 'archived' => __('Archived')] as $tab => $label)
                    <x-tabs.tab-item :active="$type === $tab" :href="route('business.ads.index', ['type' => $tab])" :textLabel="$label" />
                @endforeach
            </x-tabs.tabs>
        </div>

        <form method="GET" action="{{ route('business.ads.index') }}" class="campaign-search">
            <label class="sr-only" for="campaign-filter">{{ __('Filter campaigns') }}</label>
            <select id="campaign-filter" name="type" class="ad-button">
                @foreach(['all' => __('All Campaigns'), 'active' => __('Active'), 'draft' => __('Drafts'), 'review' => __('In Review'), 'archived' => __('Archived'), 'scheduled' => __('Scheduled'), 'attention' => __('Needs attention')] as $filter => $label)
                    <option value="{{ $filter }}" @selected($type === $filter)>{{ $label }}</option>
                @endforeach
            </select>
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
                        $edit = route('business.ads.edit', $ad->id);
                        $show = $draft ? $edit : route('business.ads.show', $ad->id);
                        $objective = data_get($ad->builder_payload, 'form.objective', $ad->objective);
                        $icon = match ($objective) {
                            'traffic' => 'cursor-02',
                            'message' => 'message-chat-circle',
                            'booking' => 'calendar-01',
                            'offer' => 'tag-03',
                            'awareness' => 'eye',
                            default => 'announcement-03',
                        };
                        $thumbnail = $ad->preview_image_url;
                        $uploadStatus = $ad->creativePublication?->status;
                        $status = match (true) {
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
                    <div class="campaign-row" role="row">
                        <div role="cell" class="campaign-label">
                            <span class="campaign-art" aria-hidden="true">
                                @if($thumbnail !== asset(config('ads.ad.default_preview')))
                                    <img src="{{ $thumbnail }}" alt="" width="44" height="44" loading="lazy">
                                @else
                                    <x-ui-icon :name="$icon" type="line" />
                                @endif
                            </span>
                            <div><a href="{{ $show }}" class="font-semibold">{{ $ad->campaign_label }}</a><small>#{{ $ad->id }}</small></div>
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
                            @if($ad->last_edited_at)
                                <time datetime="{{ $ad->last_edited_at->toIso8601String() }}" title="{{ $ad->last_edited_at->toDayDateTimeString() }}">{{ $ad->last_edited_at->diffForHumans() }}</time>
                            @else
                                {{ $ad->created_at->getFormatted() }}
                            @endif
                        </div>
                        <div role="cell" class="campaign-actions" x-data="{ panel: 'actions' }">
                            <a href="{{ $edit }}" class="ad-button campaign-continue">{{ $draft ? __('Continue') : __('Edit') }}</a>
                            <button type="button" class="ad-button campaign-more" x-ref="trigger" aria-haspopup="dialog"
                                aria-controls="campaign-actions-{{ $ad->id }}" aria-label="{{ __('More actions for :campaign', ['campaign' => $ad->campaign_label]) }}"
                                x-on:click="panel = 'actions'; $refs.dialog.showModal()"><span aria-hidden="true">⋯</span></button>
                            <dialog class="campaign-dialog" id="campaign-actions-{{ $ad->id }}" x-ref="dialog"
                                aria-labelledby="campaign-actions-title-{{ $ad->id }}"
                                x-on:click.self="$refs.dialog.close()" x-on:close="$refs.trigger.focus({ preventScroll: true })">
                                <div class="campaign-dialog-panel">
                                    <header class="campaign-dialog-header">
                                        <span class="campaign-art" aria-hidden="true"><x-ui-icon :name="$icon" type="line" /></span>
                                        <button type="button" class="campaign-dialog-close" x-ref="close" x-on:click="$refs.dialog.close()"
                                            aria-label="{{ __('labels.close') }}" autofocus><span aria-hidden="true">×</span></button>
                                    </header>
                                    <h2 id="campaign-actions-title-{{ $ad->id }}">{{ $ad->campaign_label }}</h2>
                                    <div class="campaign-dialog-options" x-show="panel === 'actions'">
                                        <form method="POST" action="{{ route('business.ads.duplicate', $ad) }}">
                                            @csrf
                                            <input type="hidden" name="creation_token" value="{{ Illuminate\Support\Str::uuid() }}">
                                            <button type="submit" class="campaign-option"><x-ui-icon name="copy-06" type="line" />{{ __('Duplicate') }}</button>
                                        </form>
                                        @if($draft)
                                            <button type="button" class="campaign-option" x-on:click="panel = 'rename'; $nextTick(() => $refs.name.focus())">
                                                <x-ui-icon name="edit-03" type="line" />{{ __('Rename') }}
                                            </button>
                                            <button type="button" class="campaign-option campaign-delete"
                                                x-on:click="panel = 'delete'; $nextTick(() => $refs.cancelDelete.focus())">
                                                <x-ui-icon name="trash-04" type="line" />{{ __('Delete') }}
                                            </button>
                                        @endif
                                    </div>
                                    @if($draft)
                                        <form class="campaign-dialog-form" method="POST" action="{{ route('business.ads.drafts.rename', $ad) }}"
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
                                        <form class="campaign-dialog-form" method="POST" action="{{ route('business.ads.destroy', $ad) }}"
                                            x-cloak x-show="panel === 'delete'">
                                            @csrf
                                            <p>{{ __('Delete this campaign draft? This action cannot be undone.') }}</p>
                                            <div class="campaign-dialog-footer">
                                                <button type="button" class="ad-button" x-ref="cancelDelete" x-on:click="panel = 'actions'; $refs.close.focus()">{{ __('labels.cancel_button') }}</button>
                                                <button type="submit" class="ad-button campaign-delete">{{ __('labels.delete_button') }}</button>
                                            </div>
                                        </form>
                                    @endif
                                </div>
                            </dialog>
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
