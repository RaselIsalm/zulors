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
                            <img src="{{ $ad->preview_image_url }}" alt="" width="40" height="40" loading="lazy">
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
                        <div role="cell" class="campaign-actions">
                            <a href="{{ $edit }}" class="ad-button campaign-continue">{{ $draft ? __('Continue') : __('Edit') }}</a>
                            <details>
                                <summary class="ad-button" aria-label="{{ __('More actions') }}">⋯</summary>
                                <form method="POST" action="{{ route('business.ads.duplicate', $ad) }}">
                                    @csrf
                                    <input type="hidden" name="creation_token" value="{{ Illuminate\Support\Str::uuid() }}">
                                    <button type="submit" class="ad-button">{{ __('Duplicate') }}</button>
                                </form>
                                @if($draft)
                                    <form method="POST" action="{{ route('business.ads.drafts.rename', $ad) }}">
                                        @csrf
                                        <label class="sr-only" for="campaign-name-{{ $ad->id }}">{{ __('Campaign name') }}</label>
                                        <input class="ad-button" id="campaign-name-{{ $ad->id }}" name="campaign_name"
                                            value="{{ $ad->campaign_name }}" placeholder="{{ __('Campaign name') }}" maxlength="120">
                                        <button type="submit" class="ad-button">{{ __('Rename') }}</button>
                                    </form>
                                    <button type="button" class="ad-button campaign-delete"
                                        x-on:click="$store.confirmModal.open({
                                            title: @js(__('Delete campaign draft?')),
                                            desc: @js(__('Delete draft :name? This action cannot be undone.', ['name' => $ad->campaign_label])),
                                            formAction: @js(route('business.ads.destroy', $ad)),
                                            cancelButtonText: @js(__('labels.cancel_button')),
                                            confirmButtonText: @js(__('labels.delete_button'))
                                        })">{{ __('Delete') }}</button>
                                @endif
                            </details>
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
