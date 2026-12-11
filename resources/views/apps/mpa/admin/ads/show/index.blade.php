@extends('adminLayout::index')

@section('pageContent')
<div x-data="alpineComponent">
    <x-page-title titleText=" {{ __('admin/ads.show_title') }}"></x-page-title>

    <section id="campaign-{{ $adData->id }}" class="my-6 space-y-4">
        @php($isInReview = $adData->campaign_status === \App\Enums\Ad\CampaignStatus::IN_REVIEW)
        @php($reviewVersion = $isInReview ? $adData->reviewSubmissionVersion() : null)
        <h2 class="font-semibold">{{ $adData->campaign_label }} · {{ $adData->campaign_status->label() }}</h2>
        @if(\App\Services\Ad\FixedViewCampaignBudget::applies($adData))
            <x-ads.fixed-view-status :ad="$adData" />
        @endif
        @if(filled($adData->display_title) || filled($adData->display_content))
            <section aria-labelledby="campaign-creative-copy-title" class="rounded-2xl border border-bord-pr bg-bg-pr p-5 text-lab-pr">
                <h3 id="campaign-creative-copy-title" class="font-semibold">{{ __('Campaign creative') }}</h3>
                @if(filled($adData->display_title))
                    <div class="mt-4">
                        <h4 class="text-sm font-medium text-lab-sc">{{ __('business/ads.form.title') }}</h4>
                        <p class="mt-1 whitespace-pre-wrap break-words">{{ $adData->display_title }}</p>
                    </div>
                @endif
                @if(filled($adData->display_content))
                    <div class="mt-4">
                        <h4 class="text-sm font-medium text-lab-sc">{{ __('business/ads.form.content') }}</h4>
                        <p class="mt-1 whitespace-pre-wrap break-words">{{ $adData->display_content }}</p>
                    </div>
                @endif
            </section>
        @endif
        <dl class="grid gap-3 rounded-2xl border border-bord-pr bg-bg-pr p-4 text-lab-pr md:grid-cols-2 md:p-5">
            <div class="min-w-0 rounded-xl border border-bord-pr bg-bg-sc p-4">
                <dt class="text-sm font-medium text-lab-sc">{{ __('Objective') }}</dt>
                <dd class="mt-1 break-words font-semibold leading-snug text-lab-pr">{{ __('business/ads.form.objectives.'.$adData->objective) }}</dd>
            </div>
            <div class="min-w-0 rounded-xl border border-bord-pr bg-bg-sc p-4">
                <dt class="text-sm font-medium text-lab-sc">{{ __('Placements') }}</dt>
                <dd class="mt-1 break-words font-semibold leading-snug text-lab-pr">{{ implode(', ', $adData->placement_flags ?: ['sidebar']) }}</dd>
            </div>
            <div class="min-w-0 rounded-xl border border-bord-pr bg-bg-sc p-4">
                <dt class="text-sm font-medium text-lab-sc">{{ __('Target audience') }}</dt>
                <dd class="mt-1 break-words font-semibold leading-snug text-lab-pr">{{ $adData->target_category ?: __('Broad') }} · {{ $adData->target_topics_text ?: __('Contextual') }}
                @foreach($adData->campaign_audience ?? [] as $filter => $value)
                    <small class="mt-1 block font-normal text-lab-pr2">{{ __(ucfirst(str_replace('_', ' ', $filter))) }} · {{ $value }}</small>
                @endforeach
            </dd></div>
            <div class="min-w-0 rounded-xl border border-bord-pr bg-bg-sc p-4">
                <dt class="text-sm font-medium text-lab-sc">{{ __('Daily budget') }}</dt>
                <dd class="mt-1 break-words font-semibold leading-snug text-lab-pr">{{ $adData->daily_budget ? \App\Support\Num::currency($adData->daily_budget) : __('Campaign budget') }}</dd>
            </div>
            <div class="min-w-0 rounded-xl border border-bord-pr bg-bg-sc p-4">
                <dt class="text-sm font-medium text-lab-sc">{{ __('Schedule') }}</dt>
                <dd class="mt-1 break-words font-semibold leading-snug text-lab-pr">{{ $adData->start_at?->copy()->setTimezone(\App\Services\Ad\CampaignDeliverySchedule::zone($adData))->format('M j, Y H:i T') ?? __('After approval') }}
                – {{ $adData->end_at?->copy()->setTimezone(\App\Services\Ad\CampaignDeliverySchedule::zone($adData))->format('M j, Y H:i T') ?? __('Until budget is spent') }}</dd></div>
            <div class="min-w-0 rounded-xl border border-bord-pr bg-bg-sc p-4">
                <dt class="text-sm font-medium text-lab-sc">{{ __('Destination') }}</dt>
                <dd class="mt-1 break-all font-semibold leading-snug text-lab-pr">{{ $adData->target_url ?: $adData->destination_type }}</dd>
            </div>
            <div class="min-w-0 rounded-xl border border-bord-pr bg-bg-sc p-4">
                <dt class="text-sm font-medium text-lab-sc">{{ __('Available ad funds') }}</dt>
                <dd class="mt-1 break-words font-semibold leading-snug text-lab-pr">{{ $walletSummary['balance']['formatted'] ?? $walletSummary['balance']['raw'] }}</dd>
            </div>
            @if($adData->approved_at)
                <div class="min-w-0 rounded-xl border border-bord-pr bg-bg-sc p-4">
                    <dt class="text-sm font-medium text-lab-sc">{{ __('Approved') }}</dt>
                    <dd class="mt-1 break-words font-semibold leading-snug text-lab-pr">{{ $adData->approved_at }} · #{{ $adData->approved_by }}</dd>
                </div>
            @endif
            @if($adData->rejection_reason || $adData->pause_reason)
                <div class="min-w-0 rounded-xl border border-bord-pr bg-bg-sc p-4">
                    <dt class="text-sm font-medium text-lab-sc">{{ __('Reason') }}</dt>
                    <dd class="mt-1 break-words font-semibold leading-snug text-lab-pr">{{ $adData->rejection_reason ?? __('business/ads.pause_reasons.'.$adData->pause_reason) }}</dd>
                </div>
            @endif
        </dl>
        @unless($isInReview)
            @unless($adData->campaign_status === \App\Enums\Ad\CampaignStatus::DRAFT)
                <form method="post" action="{{ route('admin.ads.control', $adData) }}" class="flex flex-wrap gap-4">
                    @csrf
                    @if($adData->archived_at)
                        <button class="underline" name="action" value="restore">{{ __('Restore') }}</button>
                    @else
                        @if($adData->status->isPublished() && $adData->approval->isApproved())
                            <button class="underline" name="action" value="pause">{{ __('Pause') }}</button>
                        @elseif($adData->status->isPaused() && $adData->approval->isApproved())
                            <button class="underline" name="action" value="resume">{{ __('Resume') }}</button>
                        @endif
                        <button class="underline" name="action" value="archive">{{ __('Archive') }}</button>
                    @endif
                </form>
            @endunless
        @endunless
        @if($isInReview)
            <form id="approve-campaign-form-{{ $adData->id }}" method="post" action="{{ route('admin.ads.approve', $adData) }}" class="hidden" aria-hidden="true">
                @csrf
                <input type="hidden" name="version" value="{{ $reviewVersion }}">
                <button type="submit" tabindex="-1" aria-hidden="true"></button>
            </form>
        @endif
    </section>
    @if($pendingUpdate)
        <section id="update-{{ $pendingUpdate->id }}" class="my-6 space-y-4">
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
        <section id="variant-{{ $variant->id }}" class="my-6 space-y-3">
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
            <x-ads.preview :data="$preview" :placements="$adData->placement_flags ?: ['sidebar']" :advertiser="$adData->user" />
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
						@if($isInReview)
							<x-ui.dropdown.item tag="button" type="button" x-on:click="close(); approveAd()" itemText="{{ __('admin/dd.ad.approve') }}">
								<x-slot:itemIcon><x-ui-icon type="line" name="shield-tick"></x-ui-icon></x-slot:itemIcon>
							</x-ui.dropdown.item>
							<x-ui.dropdown.item tag="button" type="button" x-on:click="close(); requestChangesAd()" itemText="{{ __('admin/dd.ad.request_changes') }}">
								<x-slot:itemIcon><x-ui-icon type="line" name="edit-02"></x-ui-icon></x-slot:itemIcon>
							</x-ui.dropdown.item>
							<x-ui.dropdown.item tag="button" type="button" :danger="true" x-on:click="close(); rejectAd()" itemText="{{ __('admin/dd.ad.reject') }}">
								<x-slot:itemIcon><x-ui-icon type="solid" name="slash-circle-01"></x-ui-icon></x-slot:itemIcon>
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
						{{ \App\Services\Ad\FixedViewCampaignBudget::isHybrid($adData) ? __('Rates per qualified event') : (\App\Services\Ad\FixedViewCampaignBudget::billsClicks($adData) ? __('Rate per qualified ad button click') : __('table.labels.price_per_view')) }}
					</x-slot:labelText>
					<x-slot:labelValue>
						@if(\App\Services\Ad\FixedViewCampaignBudget::isHybrid($adData))
							{{ __('View') }} {{ \App\Support\Num::currency($adData->price_per_view, 'USD') }} · {{ __('CTA click') }} {{ \App\Support\Num::currency($adData->price_per_click, 'USD') }}
						@else
							{{ \App\Services\Ad\FixedViewCampaignBudget::billsClicks($adData) ? \App\Support\Num::currency($adData->price_per_click, 'USD') : $adData->formatted_price_per_view }}
						@endif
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
					document.getElementById(@json('approve-campaign-form-'.$adData->id))?.requestSubmit();
				},
				requestChangesAd: () => {
					Alpine.store('confirmModal').open({
						title: @json(__('admin/prompt.request_changes_ad.title')),
						desc: @json(__('admin/prompt.request_changes_ad.description')),
						formAction: @json(route('admin.ads.reject', $adData->id)),
						confirmButtonText: @json(__('admin/dd.ad.request_changes')),
						reasonRequired: true,
						reasonLabel: @json(__('Reason shown to the advertiser')),
						decisionValue: 'changes_requested',
						version: @json($reviewVersion)
					});
				},
				rejectAd: () => {
					Alpine.store('confirmModal').open({
						title: @json(__('admin/prompt.reject_ad.title')),
						desc: @json(__('admin/prompt.reject_ad.description')),
						formAction: @json(route('admin.ads.reject', $adData->id)),
						confirmButtonText: @json(__('admin/prompt.reject_ad.confirm_btn_text')),
						reasonRequired: true,
						reasonLabel: @json(__('Reason shown to the advertiser')),
						decisionValue: 'rejected',
						version: @json($reviewVersion)
					});
				},

			}
		});
	});
</script>
@endsection
