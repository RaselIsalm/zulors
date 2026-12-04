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
        <div><dt x-text="$wire.formData.renew_once ? @js(__('business/ads.schedule.first_budget')) : @js(__('business/ads.schedule.max_total'))"></dt><dd x-text="budgetLabel"></dd></div>
        @if($upsertType === 'create' && config('ads.bangladesh.renewal_controls_enabled'))
            <div x-show="$wire.formData.renew_once"><dt>{{ __('business/ads.schedule.renew_budget') }}</dt><dd x-text="budgetLabel"></dd></div>
            <div x-show="$wire.formData.renew_once"><dt>{{ __('business/ads.schedule.renew_end') }}</dt><dd x-text="renewalEndLabel"></dd></div>
            <div x-show="$wire.formData.renew_once"><dt>{{ __('business/ads.schedule.combined_budget') }}</dt><dd x-text="combinedBudgetLabel"></dd></div>
        @endif
    </dl>
    <p class="ad-help">{{ __('business/ads.schedule.first_day') }}</p>
</div>
