@props(['ad', 'advertiser' => false])

@php($details = app(\App\Services\Ad\FixedViewCampaignBudget::class)->status($ad))
<section class="rounded-2xl border border-bord-pr bg-bg-pr p-4 text-lab-pr" aria-label="{{ __('Campaign funding and delivery') }}">
    <h3 class="font-semibold">{{ $details['reason'] === 'insufficient_funds' ? __('Approved · Funding required') : __('Campaign funding and delivery') }}</h3>
    <dl class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        @foreach(['Reserved' => 'reserved_cents', 'Spent' => 'spent_cents', 'Remaining budget' => 'remaining_cents', 'Refunded' => 'refunded_cents'] as $label => $key)
            <div>
                <dt class="text-sm text-lab-sc">{{ __($label) }}</dt>
                <dd class="font-medium">{{ \App\Support\Num::currency($details[$key] / 100, 'USD') }}</dd>
            </div>
        @endforeach
    </dl>
    <p class="mt-3 text-sm text-lab-sc">
        {{ __('Spent today') }} {{ \App\Support\Num::currency($details['spent_today_cents'] / 100, 'USD') }}
        · {{ __('Daily limit') }} {{ \App\Support\Num::currency($ad->daily_budget, 'USD') }}
        @if($advertiser)
            @if($details['hybrid'])
                · {{ __('Qualified views and button clicks, when present, count toward spend') }}
            @elseif($details['bills_clicks'])
                · {{ __('Qualified ad button clicks count toward spend') }}
            @else
                · {{ __('Qualified views count toward spend') }}
            @endif
        @elseif($details['hybrid'])
            · {{ __('Qualified view rate') }} {{ \App\Support\Num::currency($details['view_rate_cents'] / 100, 'USD') }}
            · {{ __('Qualified CTA click rate') }} {{ \App\Support\Num::currency($details['click_rate_cents'] / 100, 'USD') }}
        @else
            · {{ $details['bills_clicks'] ? __('Rate per qualified ad button click') : __('Rate per viewable impression') }} {{ \App\Support\Num::currency($details['rate_cents'] / 100, 'USD') }}
        @endif
        · {{ $details['timezone'] }}
    </p>
    @if($details['reason'])
        <p class="mt-2">{{ __('business/ads.pause_reasons.'.$details['reason']) }}</p>
    @endif
    @if($details['next_eligible_at'])
        <p class="mt-2 text-sm text-lab-sc">{{ __('Next scheduled opportunity') }}
            {{ \Illuminate\Support\Carbon::parse($details['next_eligible_at'])->setTimezone($details['timezone'])->format('M j, Y · H:i T') }}
        </p>
    @endif
    @if($details['reason'] === 'insufficient_funds' || $ad->campaign_status === \App\Enums\Ad\CampaignStatus::IN_REVIEW)
        @php($available = app(\App\Services\Ad\AdRewardService::class)->getWalletSummary($ad->user)['balance']['raw'])
        @php($shortfall = max(0, $details['remaining_cents'] - $details['reserved_cents'] - \App\Services\Ad\BangladeshAdBudget::cents($available)))
    @endif
    @if(isset($shortfall) && $shortfall > 0)
        <p class="mt-2">{{ __('Additional funds needed') }} {{ \App\Support\Num::currency($shortfall / 100, 'USD') }}</p>
    @endif
    @if($advertiser && $details['reason'] === 'insufficient_funds')
        @if($shortfall > 0)
            <a class="mt-2 inline-block underline" href="{{ route('business.wallet.index') }}">{{ __('Add funds') }}</a>
        @else
            <p class="mt-2">{{ __('Funds are available. Resume to start or schedule delivery.') }}</p>
            <form method="POST" class="mt-2" action="{{ route('business.ads.publish', $ad) }}">
                @csrf
                <button class="underline" type="submit">{{ __('Resume campaign') }}</button>
            </form>
        @endif
    @endif
    @if($advertiser && $ad->campaign_status === \App\Enums\Ad\CampaignStatus::COMPLETED && config('ads.campaign_draft_writes_enabled'))
        <form method="POST" class="mt-2" action="{{ route('business.ads.duplicate', $ad) }}">
            @csrf
            <input type="hidden" name="creation_token" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
            <button class="underline" type="submit">{{ __('Duplicate as draft') }}</button>
        </form>
    @endif
</section>
