@extends('adminLayout::index')

@section('pageContent')
    <x-page-title titleText=" {{ __('admin/ads.index_title') }}"></x-page-title>

    @include('admin::ads.index.parts.pending-count')
    <div class="mb-4 overflow-x-auto">
        <x-tabs.tabs>
            <x-tabs.tab-item :active="$filters['type'] === 'all'" :href="route('admin.ads.index')" :textLabel="__('All Campaigns')" />
            @foreach(\App\Enums\Ad\CampaignStatus::cases() as $state)
                <x-tabs.tab-item :active="$filters['type'] === $state->value"
                    :href="route('admin.ads.index', ['type' => $state->value])"
                    :textLabel="$state === \App\Enums\Ad\CampaignStatus::IN_REVIEW ? __('Pending Approval') : $state->label()" />
            @endforeach
        </x-tabs.tabs>
    </div>

    <div data-campaign-review-results>
    @if($pending)
        <form action="{{ route('admin.ads.index') }}" method="get" class="mb-4">
            <input type="hidden" name="type" value="in_review">
            <x-search.searchbar :value="$filters['search']" :cancelUrl="route('admin.ads.index', ['type' => 'in_review'])" />
        </form>
        @if($batch = session('campaignBulkResults'))
            <section aria-label="{{ __('Bulk approval results') }}" role="status"
                class="mb-4 rounded-xl border border-bord-pr bg-bg-pr p-4 text-lab-pr">
                <p class="font-semibold">{{ __('Bulk approval results') }}</p>
                <p>{{ __(':active active · :scheduled scheduled · :waiting approved, not delivering · :skipped skipped · :failed failed', [
                    'active' => $batch['active'], 'scheduled' => $batch['scheduled'], 'waiting' => $batch['waiting'],
                    'skipped' => collect($batch['items'])->where('kind', 'skipped')->count(),
                    'failed' => collect($batch['items'])->where('kind', 'failed')->count(),
                ]) }}</p>
                @if($batch['items'])
                    <ul class="mt-2 space-y-1">
                        @foreach($batch['items'] as $result)
                            <li>#{{ $result['id'] }} · {{ $result['reason'] }}</li>
                        @endforeach
                    </ul>
                @endif
            </section>
        @endif
        @if($errors->isNotEmpty())
            <p role="alert" class="mb-4 text-red-900">{{ __('Review the current list and select up to 10 campaigns to approve.') }}</p>
        @endif
        @php($approvalIds = $pending->where('kind', 'campaign')->filter(fn ($item) => $ads->has($item->ad_id))->pluck('ad_id')->map(fn ($id) => (string) $id)->values())
        <form action="{{ route('admin.ads.bulk-approve') }}" method="post" data-campaign-bulk-approval
            x-data="{ selected: [], eligible: @js($approvalIds), submitting: false }"
            x-bind:data-selection-active="(selected.length > 0 || submitting) ? '' : null"
            x-on:submit="if (submitting || !selected.length || !$refs.confirmation.open) { $event.preventDefault() } else { submitting = true }">
            @csrf
            <input type="hidden" name="search" value="{{ $filters['search'] }}">
            <input type="hidden" name="page" value="{{ $pending->currentPage() }}">
            @if($approvalIds->isNotEmpty())
                <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
                    <label class="inline-flex cursor-pointer items-center gap-2 text-lab-pr">
                        <input type="checkbox" class="size-4 accent-brand-900" disabled
                            x-bind:disabled="submitting"
                            x-bind:checked="selected.length === eligible.length"
                            x-effect="$el.indeterminate = selected.length > 0 && selected.length < eligible.length"
                            x-on:change="selected = $event.target.checked ? [...eligible] : []">
                        {{ __('Select all on this page') }}
                    </label>
                    <button type="button" x-ref="approve" disabled x-bind:disabled="!selected.length || submitting"
                        x-on:click="$refs.confirmation.showModal()"
                        class="rounded-lg bg-brand-900 px-4 py-2 font-medium text-white disabled:opacity-50">
                        {{ __('Approve selected') }} <span x-text="'(' + selected.length + ')'">(0)</span>
                    </button>
                </div>
                <dialog x-ref="confirmation" aria-labelledby="campaign-bulk-confirm-title"
                    x-on:cancel="if (submitting) $event.preventDefault()"
                    x-on:close="$refs.approve.focus()"
                    class="m-auto w-full max-w-md rounded-xl border border-bord-pr bg-bg-pr p-6 text-lab-pr backdrop:bg-black/50">
                    <h2 id="campaign-bulk-confirm-title" class="text-lg font-semibold">{{ __('Confirm campaign approval') }}</h2>
                    <p class="mt-2 text-lab-sc">
                        {{ __('Selected campaigns') }} <strong x-text="selected.length"></strong>
                    </p>
                    <p class="mt-2 text-lab-sc">{{ __('Approval may reserve campaign funds. Unselected campaigns stay in Pending Approval.') }}</p>
                    <div class="mt-5 flex flex-wrap justify-end gap-3">
                        <button type="button" autofocus x-on:click="$refs.confirmation.close()" x-bind:disabled="submitting"
                            class="rounded-lg border border-bord-pr px-4 py-2">{{ __('Cancel') }}</button>
                        <button type="submit" x-bind:disabled="submitting"
                            class="rounded-lg bg-brand-900 px-4 py-2 font-medium text-white disabled:opacity-50">
                            <span x-text="submitting ? @js(__('Approving…')) : @js(__('Confirm approval'))">{{ __('Confirm approval') }}</span>
                        </button>
                    </div>
                </dialog>
            @endif
        <ol class="divide-y divide-bord-pr overflow-hidden rounded-xl border border-bord-pr bg-bg-pr text-lab-pr" aria-label="{{ __('Pending Approval') }}">
            @forelse($pending as $item)
                @php($campaign = $ads->get($item->ad_id))
                @if($campaign)
                    <li class="flex flex-wrap justify-between gap-3 px-4 py-4">
                        <div>
                            <strong>#{{ $campaign->id }} {{ $campaign->campaign_label }}</strong>
                            <p class="text-par-s text-lab-sc">{{ $campaign->user->name }} · {{ match($item->kind) {
                                'update' => __('Campaign update'),
                                'variant' => __('Creative variant'),
                                default => __('New campaign'),
                            } }}</p>
                        </div>
                        <div class="flex items-center gap-4">
                            <a class="font-medium text-brand-900 underline" href="{{ route('admin.ads.show', $campaign) . '#' . $item->kind . '-' . $item->review_id }}">{{ __('Review') }}</a>
                            @if($item->kind === 'campaign')
                                <input type="checkbox" value="{{ $campaign->id }}" disabled x-bind:disabled="submitting"
                                    x-model="selected" class="size-4 cursor-pointer accent-brand-900"
                                    aria-label="{{ __('Select campaign #:id', ['id' => $campaign->id]) }}">
                                <template x-if="selected.includes(@js((string) $campaign->id))">
                                    <span hidden>
                                        <input type="hidden" name="items[{{ $loop->index }}][id]" value="{{ $campaign->id }}">
                                        <input type="hidden" name="items[{{ $loop->index }}][version]" value="{{ $campaign->reviewSubmissionVersion() }}">
                                    </span>
                                </template>
                            @endif
                        </div>
                    </li>
                @endif
            @empty
                <li class="px-4 py-4 text-lab-sc">{{ __('No campaigns waiting for review.') }}</li>
            @endforelse
        </ol>
        </form>
        {{ $pending->onEachSide(1)->links('pagination.index') }}
    @else
    <x-table.table>
		<x-slot:filter>
			<div class="mb-4">
				<form action="{{ route('admin.ads.index') }}" method="GET">
					<input type="hidden" name="type" value="{{ $filters['type'] }}">
                    <x-search.searchbar :value="$filters['search']" :cancelUrl="route('admin.ads.index')" />
					<div class="mt-1">
						<x-search.desc description="{{ __('Search by campaign ID, name, or advertiser.') }}" />
					</div>
				</form>
			</div>
		</x-slot:filter>
		<x-table.thead>
			<x-table.th>{{ __('table.labels.author') }}</x-table.th>
			<x-table.th>{{ __('table.labels.title') }}</x-table.th>
			<x-table.th>{{ __('table.labels.status') }}</x-table.th>
			<x-table.th>{{ __('table.labels.approval') }}</x-table.th>
			<x-table.th>{{ __('table.labels.total_budget') }}</x-table.th>
			<x-table.th>{{ __('table.labels.spends') }}</x-table.th>
			<x-table.th>#ID</x-table.th>
			<x-table.th>{{ __('labels.table.actions') }}</x-table.th>
		</x-table.thead>
		<x-table.tbody>
			@if($ads->isNotEmpty())
				@foreach ($ads as $adData)
					@include('admin::ads.index.parts.ad-item', [
						'adData' => $adData
					])
				@endforeach
			@else
				<x-table.empty colspan="8"></x-table.empty>
			@endif
		</x-table.tbody>
	</x-table.table>

	@unless($ads->isEmpty())
		<div class="mt-4">
			{{ $ads->onEachSide(1)->withQueryString()->links('pagination.index') }}
		</div>
	@endunless
    @endif
    </div>
@endsection
