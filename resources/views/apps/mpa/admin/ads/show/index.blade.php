@extends('adminLayout::index')

@section('pageContent')
<div x-data="alpineComponent">
    <x-page-title titleText=" {{ __('admin/ads.show_title') }}"></x-page-title>

    @if($pendingUpdate)
        <section class="my-6 space-y-4">
            <h2 class="font-semibold">{{ __('Campaign update in review') }}</h2>
            <div class="grid gap-4 md:grid-cols-2">
                <div><h3>{{ __('Current version') }}</h3><x-entity.previews.ad :adData="$adData" /></div>
                <div><h3>{{ __('Proposed version') }}</h3><x-entity.previews.ad :adData="$pendingUpdate->draft" /></div>
            </div>
            <dl>
                @foreach(['campaign_name', 'headline', 'content', 'primary_text', 'cta_type', 'destination_type', 'target_url', 'objective', 'placement_flags', 'target_topics', 'target_category', 'frequency_cap', 'price_per_view', 'start_at', 'end_at'] as $field)
                    @if($adData->getRawOriginal($field) !== $pendingUpdate->draft->getRawOriginal($field))
                        <dt class="font-semibold">{{ __(str_replace('_', ' ', ucfirst($field))) }}</dt>
                        <dd class="break-all">{{ $adData->getRawOriginal($field) ?? '—' }} → {{ $pendingUpdate->draft->getRawOriginal($field) ?? '—' }}</dd>
                    @endif
                @endforeach
            </dl>
            <form method="POST" action="{{ route('admin.ads.revisions.decide', [$adData->id, $pendingUpdate->id]) }}" class="space-y-2">
                @csrf
                <label class="block">{{ __('Rejection reason') }} <textarea name="reason" maxlength="1000"></textarea></label>
                @foreach($errors->all() as $error)<p role="alert">{{ $error }}</p>@endforeach
                <button class="font-semibold mr-4" name="decision" value="approve">{{ __('Approve update') }}</button>
                <button class="font-semibold" name="decision" value="reject">{{ __('Reject update') }}</button>
                <button class="font-semibold ml-4" name="decision" value="request_changes">{{ __('Request changes') }}</button>
            </form>
        </section>
    @endif

    @foreach($pendingVariants as $variant)
        <section class="my-6 space-y-3">
            <h2 class="font-semibold">{{ __('Creative variant in review') }}</h2>
            <div class="grid gap-4 md:grid-cols-2">
                <div><h3>{{ __('Current version') }}</h3><p>{{ $adData->display_title }}</p><p>{{ $adData->display_content }}</p></div>
                <div><h3>{{ __('Proposed version') }}</h3><p>{{ $variant->headline }}</p><p>{{ $variant->caption }}</p></div>
            </div>
            <form method="POST" action="{{ route('admin.ads.variants.decide', [$adData, $variant]) }}" class="space-y-2">
                @csrf
                <label class="block">{{ __('Rejection reason') }} <textarea name="reason" maxlength="1000"></textarea></label>
                <button class="font-semibold mr-4" name="decision" value="approved">{{ __('Approve variant') }}</button>
                <button class="font-semibold" name="decision" value="rejected">{{ __('Reject variant') }}</button>
            </form>
        </section>
    @endforeach

	<x-sided-content>
		<x-slot:sideContent>
			<x-entity.previews.ad :adData="$adData"></x-entity.previews.ad>
		</x-slot:sideContent>

		<div class="mb-8">
			<x-entity.header
				avatarUrl="{{ $adData->user->avatar_url }}"
				name="{{ $adData->user->name }}"
			caption="{{ $adData->user->caption }}">
				<x-slot:controlOptions>
					<x-ui.dropdown.dropdown>
						<x-slot:dropdownButton>
							<span class="opacity-50 hover:opacity-100">
								<x-ui.buttons.icon></x-ui.buttons.icon>
							</span>
						</x-slot:dropdownButton>

						<x-ui.dropdown.item tag="a" href="{{ $adData->user->profile_url }}" target="_blank" itemText="{{ __('admin/dd.user.view_profile') }}">
							<x-slot:itemIcon>
								<x-ui-icon type="line" name="user-02"></x-ui-icon>
							</x-slot:itemIcon>
						</x-ui.dropdown.item>
						<x-div></x-div>
						@if($adData->approval->isPending())
							<x-ui.dropdown.item x-on:click="approveAd" itemText="{{ __('admin/dd.ad.approve') }}">
								<x-slot:itemIcon>
									<x-ui-icon type="line" name="shield-tick"></x-ui-icon>
								</x-slot:itemIcon>
							</x-ui.dropdown.item>
							<x-ui.dropdown.item :danger="true" x-on:click="rejectAd" itemText="{{ __('admin/dd.ad.reject') }}">
								<x-slot:itemIcon>
									<x-ui-icon type="solid" name="slash-circle-01"></x-ui-icon>
								</x-slot:itemIcon>
							</x-ui.dropdown.item>
						@endif
						<x-div></x-div>
						<x-ui.dropdown.item :danger="true" x-on:click="deleteAd" itemText="{{ __('admin/dd.ad.delete') }}">
							<x-slot:itemIcon>
								<x-ui-icon type="line" name="trash-04"></x-ui-icon>
							</x-slot:itemIcon>
						</x-ui.dropdown.item>
					</x-ui.dropdown.dropdown>
				</x-slot:controlOptions>
			</x-entity.header>
		</div>

		<div class="mb-4">
			<x-entity.title title="{{ __('admin/ads.about_ad') }}" caption="{{ $adData->created_at->getFormatted() }}"></x-entity.title>
		</div>
		<div class="mb-6">
			<x-counter.counter>
				<x-counter.counter-item counterValue="{{ $adData->formatted_total_budget }}" captionText="{{ __('table.labels.total_budget') }}"></x-counter.counter-item>
				<x-counter.counter-item counterValue="{{ $adData->formatted_spent_budget }}" captionText="{{ __('table.labels.spends') }}"></x-counter.counter-item>
				<x-counter.counter-item counterValue="{{ $adData->views_count }}" captionText="{{ __('labels.views') }}"></x-counter.counter-item>
			</x-counter.counter>
		</div>

		<div class="mb-6">
			<x-line-table.table>
				<x-line-table.row>
					<x-slot:labelText>
						{{ __('table.labels.author') }}
					</x-slot:labelText>
					<x-slot:labelValue>
						<a href="{{ route('admin.users.show', $adData->user->id) }}" target="_blank" class="underline">
							{{ $adData->user->name }}
						</a>
					</x-slot:labelValue>
				</x-line-table.row>
				<x-line-table.row>
					<x-slot:labelText>
						{{ __('table.labels.approval') }}
					</x-slot:labelText>
					<x-slot:labelValue>
						{{ $adData->approval->label() }} {{ $adData->approval->emoji() }}
					</x-slot:labelValue>
				</x-line-table.row>
				<x-line-table.row>
					<x-slot:labelText>
						{{ __('table.labels.status') }}
					</x-slot:labelText>
					<x-slot:labelValue>
						{{ $adData->status->label() }} {{ $adData->status->emoji() }}
					</x-slot:labelValue>
				</x-line-table.row>
				@if($adData->pause_reason)
					<x-line-table.row>
						<x-slot:labelText>
							{{ __('business/ads.ad_is_paused') }}
						</x-slot:labelText>
						<x-slot:labelValue>
							{{ __('business/ads.pause_reasons.' . $adData->pause_reason) }}
						</x-slot:labelValue>
					</x-line-table.row>
				@endif
				<x-line-table.row>
					<x-slot:labelText>
						{{ __('business/ads.funding_status') }}
					</x-slot:labelText>
					<x-slot:labelValue>
						{{ $adData->funding_metadata ? __('business/ads.funded') : __('business/ads.not_funded') }}
					</x-slot:labelValue>
				</x-line-table.row>
				@if($adData->funding_metadata)
					<x-line-table.row>
						<x-slot:labelText>
							{{ __('business/ads.reward_credit_budget') }}
						</x-slot:labelText>
						<x-slot:labelValue>
							{{ \App\Support\Num::currency((float) data_get($adData->funding_metadata, 'reward_amount', 0)) }}
						</x-slot:labelValue>
					</x-line-table.row>
					<x-line-table.row>
						<x-slot:labelText>
							{{ __('business/ads.cash_budget') }}
						</x-slot:labelText>
						<x-slot:labelValue>
							{{ \App\Support\Num::currency((float) data_get($adData->funding_metadata, 'cash_amount', 0)) }}
						</x-slot:labelValue>
					</x-line-table.row>
				@endif
				<x-line-table.row>
					<x-slot:labelText>
						{{ __('table.labels.total_budget') }}
					</x-slot:labelText>
					<x-slot:labelValue>
						{{ $adData->formatted_total_budget }}
					</x-slot:labelValue>
				</x-line-table.row>
				<x-line-table.row>
					<x-slot:labelText>
						{{ __('table.labels.spends') }}
					</x-slot:labelText>
					<x-slot:labelValue>
						{{ $adData->formatted_spent_budget }}
					</x-slot:labelValue>
				</x-line-table.row>
				<x-line-table.row>
					<x-slot:labelText>
						{{ __('table.labels.price_per_view') }}
					</x-slot:labelText>
					<x-slot:labelValue>
						{{ $adData->formatted_price_per_view }}
					</x-slot:labelValue>
				</x-line-table.row>
				<x-line-table.row>
					<x-slot:labelText>
						{{ __('table.labels.last_charge_at') }}
					</x-slot:labelText>
					<x-slot:labelValue>
						@if($adData->last_charge_at)
							{{ $adData->last_charge_at->getFormatted() }}
						@else
							{{ __('labels.never') }}
						@endif
					</x-slot:labelValue>
				</x-line-table.row>
				<x-line-table.row>
					<x-slot:labelText>
						{{ __('labels.views') }}
					</x-slot:labelText>
					<x-slot:labelValue>
						{{ $adData->views_count }}
					</x-slot:labelValue>
				</x-line-table.row>
				<x-line-table.row>
					<x-slot:labelText>
						{{ __('business/ads.clicks') }}
					</x-slot:labelText>
					<x-slot:labelValue>
						{{ $adData->clicks_count }}
					</x-slot:labelValue>
				</x-line-table.row>
				<x-line-table.row>
					<x-slot:labelText>
						{{ __('business/ads.remaining_budget') }}
					</x-slot:labelText>
					<x-slot:labelValue>
						{{ $adData->formatted_remaining_budget }}
					</x-slot:labelValue>
				</x-line-table.row>
				<x-line-table.row>
					<x-slot:labelText>
						{{ __('business/ads.target_topics') }}
					</x-slot:labelText>
					<x-slot:labelValue>
						{{ $adData->target_topics_text ?: __('labels.not_available') }}
					</x-slot:labelValue>
				</x-line-table.row>
			</x-line-table.table>
		</div>
		<div class="mb-4">
			<x-entity.title title="{{ __('labels.additional_info') }}"></x-entity.title>
		</div>

		<x-striped-table.table>
			<x-striped-table.row>
				<x-slot:labelText>
					#ID
				</x-slot:labelText>
				<x-slot:labelValue>
					{{ $adData->id }}
				</x-slot:labelValue>
			</x-striped-table.row>
			<x-striped-table.row>
				<x-slot:labelText>
					{{ __('table.labels.last_show_at') }}
				</x-slot:labelText>
				<x-slot:labelValue>
					@if($adData->last_show_at)
						{{ $adData->last_show_at->getFormatted() }}
					@else
						{{ __('labels.never') }}
					@endif
				</x-slot:labelValue>
			</x-striped-table.row>
		</x-striped-table.table>
	</x-sided-content>
</div>

<script>
	window.addEventListener('alpine:init', () => {
		Alpine.data('alpineComponent', () => {
			return {
				deleteAd: () => {
					Alpine.store('confirmModal').open({
						title: "{{ __('admin/prompt.delete_ad.title') }}",
						desc: "{{ __('admin/prompt.delete_ad.description') }}",
						formAction: "{{ route('admin.ads.destroy', $adData->id) }}"
					});
				},
				approveAd: () => {
					Alpine.store('confirmModal').open({
						title: "{{ __('admin/prompt.approve_ad.title') }}",
						desc: "{{ __('admin/prompt.approve_ad.description') }}",
						formAction: "{{ route('admin.ads.approve', $adData->id) }}",
						confirmButtonText: "{{ __('admin/prompt.approve_ad.confirm_btn_text') }}"
					});
				},
				rejectAd: () => {
					Alpine.store('confirmModal').open({
						title: "{{ __('admin/prompt.reject_ad.title') }}",
						desc: "{{ __('admin/prompt.reject_ad.description') }}",
						formAction: "{{ route('admin.ads.reject', $adData->id) }}",
						confirmButtonText: "{{ __('admin/prompt.reject_ad.confirm_btn_text') }}",
						reasonRequired: true,
						reasonLabel: "{{ __('Rejection reason') }}"
					});
				},

			}
		});
	});
</script>
@endsection
