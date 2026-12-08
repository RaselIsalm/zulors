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
                        <a class="font-medium text-brand-900 underline" href="{{ route('admin.ads.show', $campaign) . '#' . $item->kind . '-' . $item->review_id }}">{{ __('Review') }}</a>
                    </li>
                @endif
            @empty
                <li class="px-4 py-4 text-lab-sc">{{ __('No campaigns waiting for review.') }}</li>
            @endforelse
        </ol>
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
