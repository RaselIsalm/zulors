<aside class="ad-review-panel ad-budget-summary" aria-labelledby="ad-review-budget">
    <h3 id="ad-review-budget">{{ __('business/ads.review.budget_schedule') }}</h3>
    <dl>
        <div><dt>{{ __('business/ads.review.maximum_spend') }}</dt><dd>{{ \App\Support\Num::currency($reviewBudget['total']) }}</dd></div>
        @if($reviewBudget['remaining'] !== null)
            <div><dt>{{ __('business/ads.remaining_budget') }}</dt><dd>{{ \App\Support\Num::currency($reviewBudget['remaining']) }}</dd></div>
        @endif
        @if($reviewBudget['daily_average'] !== null)
            <div><dt>{{ __('business/ads.review.daily_average') }}</dt><dd>{{ \App\Support\Num::currency($reviewBudget['daily_average']) }}</dd></div>
        @endif
        <div><dt>{{ __('business/ads.form.start_at') }}</dt><dd>{{ $reviewBudget['start'] ?? __('business/ads.review.after_approval_and_funding') }}</dd></div>
        <div><dt>{{ __('business/ads.form.end_at') }}</dt><dd>{{ $reviewBudget['end'] ?? __('business/ads.builder.no_end') }}</dd></div>
        @if($reviewBudget['duration_minutes'] !== null)
            <div><dt>{{ __('business/ads.review.duration') }}</dt><dd>{{ \Carbon\CarbonInterval::minutes($reviewBudget['duration_minutes'])->cascade()->forHumans() }}</dd></div>
        @endif
        <div><dt>{{ __('business/ads.review.timezone') }}</dt><dd>{{ $reviewBudget['timezone'] }}</dd></div>
        <div><dt>{{ __('business/ads.funding_status') }}</dt><dd>{{ __('business/ads.review.funding_' . $reviewBudget['funding']) }}</dd></div>
    </dl>
    @if($reviewBudget['funding'] === 'shortfall')
        <p class="ad-notice" role="status">{{ __('business/ads.review.funding_warning', ['amount' => \App\Support\Num::currency($reviewBudget['shortfall'])]) }}</p>
    @endif
    <details class="ad-budget-details">
        <summary>{{ __('business/ads.review.budget_details') }}</summary>
        <dl>
            <div><dt>{{ __('business/ads.builder.bid') }}</dt><dd>{{ \App\Support\Num::currency($reviewBudget['bid']) }}</dd></div>
            @if($reviewBudget['max_views'] !== null)
                <div><dt>{{ __('business/ads.review.possible_views') }}</dt><dd>{{ number_format($reviewBudget['max_views']) }}</dd></div>
            @endif
        </dl>
        <p class="ad-help">{{ __('business/ads.review.estimate_help') }}</p>
    </details>
</aside>
