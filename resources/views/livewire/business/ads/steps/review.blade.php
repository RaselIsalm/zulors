<section class="ad-section ad-review-section" data-ad-step="6" aria-labelledby="ad-review-title" wire:key="ad-step-6" x-show="activeSection === 6"
    x-transition:enter="ad-section-transition" x-transition:enter-start="ad-section-enter-start"
    x-transition:enter-end="ad-section-enter-end" x-transition:leave="ad-section-transition"
    x-transition:leave-start="ad-section-leave-start" x-transition:leave-end="ad-section-leave-end" x-cloak>
    <div class="ad-section-heading">
        <x-ads.icon name="eye" type="line" class="ad-section-icon" />
        <div>
            <h2 id="ad-review-title" tabindex="-1">{{ __('business/ads.builder.review') }}</h2>
            <p>{{ __('business/ads.builder.steps.6.help') }}</p>
        </div>
    </div>
    <div class="ad-section-body">
        <div class="ad-review-heading">
            <button type="button" class="ad-button" x-show="!previewDesktop" x-on:click="openPreview()">{{ __('Ad preview') }}</button>
        </div>
        <section class="ad-review-panel" aria-labelledby="ad-campaign-details">
            <h3 id="ad-campaign-details" tabindex="-1">{{ __('business/ads.builder.review_details') }}</h3>
            <ul class="ad-review-rows">
                @foreach(array_slice(__('business/ads.builder.steps'), 0, 5, true) as $number => $step)
                    <li class="ad-review-row">
                        <x-ads.icon :name="$step['icon']" type="line" class="ad-section-icon" />
                        <div>
                            <strong>{{ $step['title'] }}</strong>
                            <span x-text="reviewSummary({{ $number }})" :title="reviewSummary({{ $number }})"></span>
                        </div>
                        <button type="button" class="ad-button ad-edit"
                            x-on:click="goToSection({{ $number }})"
                            aria-label="{{ __('business/ads.builder.edit_section', ['section' => $step['title']]) }}">
                            {{ __('business/ads.builder.edit') }}
                        </button>
                    </li>
                @endforeach
            </ul>
        </section>
        <section class="ad-review-panel ad-budget-summary" aria-labelledby="ad-review-budget">
            <h3 id="ad-review-budget">{{ __('business/ads.review.budget_schedule') }}</h3>
            @if($reviewBudget)
            <dl x-show="reviewReady">
                <div><dt>{{ __('business/ads.review.maximum_spend') }}</dt><dd>{{ \App\Support\Num::currency($reviewBudget['total'], $reviewBudget['currency']) }}</dd></div>
                @if($reviewBudget['daily_budget'] !== null)
                    <div><dt>{{ __('Daily budget') }}</dt><dd>{{ \App\Support\Num::currency($reviewBudget['daily_budget'], $reviewBudget['currency']) }}</dd></div>
                @endif
                @if($reviewBudget['duration_days'] !== null)
                    <div><dt>{{ __('Duration (days)') }}</dt><dd>{{ $reviewBudget['duration_days'] }}</dd></div>
                @endif
                @if($reviewBudget['renewal_budget'] !== null)
                    <div><dt>{{ __('business/ads.schedule.renew_budget') }}</dt><dd>{{ \App\Support\Num::currency($reviewBudget['renewal_budget'], $reviewBudget['currency']) }}</dd></div>
                @endif
                @if($reviewBudget['remaining'] !== null)
                    <div><dt>{{ __('business/ads.remaining_budget') }}</dt><dd>{{ \App\Support\Num::currency($reviewBudget['remaining'], $reviewBudget['currency']) }}</dd></div>
                @endif
                @if($reviewBudget['daily_average'] !== null)
                    <div><dt>{{ __('business/ads.review.daily_average') }}</dt><dd>{{ \App\Support\Num::currency($reviewBudget['daily_average'], $reviewBudget['currency']) }}</dd></div>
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
                <p class="ad-notice" role="status" x-show="reviewReady">{{ __('business/ads.review.funding_warning', ['amount' => \App\Support\Num::currency($reviewBudget['shortfall'], $reviewBudget['currency'])]) }}</p>
            @endif
            <details class="ad-budget-details" x-show="reviewReady">
                <summary>{{ __('business/ads.review.budget_details') }}</summary>
                <dl>
                    @unless($fixedViewBudget)
                        <div><dt>{{ __('business/ads.builder.bid') }}</dt><dd>{{ \App\Support\Num::currency($reviewBudget['bid'], $reviewBudget['currency']) }}</dd></div>
                    @endunless
                    @if($reviewBudget['max_views'] !== null)
                        <div><dt>{{ __('business/ads.review.possible_views') }}</dt><dd>{{ number_format($reviewBudget['max_views']) }}</dd></div>
                    @endif
                    @if($reviewBudget['max_clicks'] !== null)
                        <div><dt>{{ __('Maximum billable clicks') }}</dt><dd>{{ number_format($reviewBudget['max_clicks']) }}</dd></div>
                    @endif
                </dl>
                <p class="ad-help">{{ $reviewBudget['hybrid'] ? __('Each qualified view is charged; a qualified CTA click adds another charge. If there is no button or no click, only the view is charged. Social likes, comments, shares and saves are free. Total spend stays within the campaign and daily budgets.') : ($reviewBudget['bills_clicks'] ? __('Charges apply once per qualified delivery when a viewer clicks the ad button. Delivery and clicks are not guaranteed.') : __('business/ads.review.estimate_help')) }}</p>
                <p class="ad-help">{{ __('business/ads.review.viewable_help', [
                    'percent' => $reviewBudget['viewable_percent'],
                    'image' => $reviewBudget['image_viewable_seconds'],
                    'video' => $reviewBudget['video_viewable_seconds'],
                ]) }}</p>
            </details>
            @endif
            @if($fixedBudget)
                <div x-data="adSchedule" x-show="!reviewReady">
                    @include('livewire.business.ads.steps.schedule-summary')
                </div>
            @else
                <dl x-show="!reviewReady">
                    <div><dt>{{ __('business/ads.review.maximum_spend') }}</dt><dd x-text="formatBudget($wire.formData.total_budget)"></dd></div>
                    <div><dt>{{ __('business/ads.form.start_at') }}</dt><dd x-text="$wire.formData.start_at || @js(__('business/ads.review.after_approval_and_funding'))"></dd></div>
                    <div><dt>{{ __('business/ads.form.end_at') }}</dt><dd x-text="$wire.formData.end_at || @js(__('business/ads.builder.no_end'))"></dd></div>
                    <div><dt>{{ __('business/ads.review.timezone') }}</dt><dd>{{ config('app.timezone', 'UTC') }}</dd></div>
                </dl>
            @endif
        </section>
        @include('livewire.business.ads.steps.review-submit')
    </div>
</section>
