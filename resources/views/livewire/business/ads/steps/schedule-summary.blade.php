<div class="ad-budget-summary ad-schedule-summary" aria-label="{{ __('business/ads.schedule.title') }}">
    <dl>
        <div>
            <dt x-show="mode === 'automatic'">{{ __('business/ads.schedule.estimated_start') }}</dt>
            <dt x-show="mode === 'scheduled'">{{ __('business/ads.schedule.start_date') }}</dt>
            <dd x-text="startLabel"></dd>
        </div>
        <div>
            <dt x-show="mode === 'automatic'">{{ __('business/ads.schedule.estimated_end') }}</dt>
            <dt x-show="mode === 'scheduled'">{{ __('business/ads.schedule.end') }}</dt>
            <dd x-text="endLabel"></dd>
        </div>
        <div><dt>{{ __('business/ads.schedule.max_total') }}</dt><dd x-text="budgetLabel"></dd></div>
    </dl>
    <p class="ad-help">{{ __('business/ads.schedule.first_day') }}</p>
</div>
