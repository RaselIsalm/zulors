@if($fixedBudget)
    @include('livewire.business.ads.steps.audience-bangladesh')
@else
<div class="ad-field-grid">
<x-form.text-input labelIcon="wallet-03" labelIconType="line" name="formData.total_budget" wire:model="formData.total_budget" labelText="{{ __('business/ads.builder.budget') }}" inputType="number" :isReadonly="$upsertType === 'edit' || $revisionId" step="0.01" min="{{ config('ads.ad.validation.total_budget.min') }}" max="{{ config('ads.ad.validation.total_budget.max') }}">
 <x-slot:feedbackInfo>{{ __('business/ads.form.' . ($fixedViewBudget ? 'fixed_budget_helper' : 'budget_helper')) }}</x-slot:feedbackInfo>
</x-form.text-input>
@if($fixedViewBudget)
    <x-form.text-input labelIcon="wallet-03" labelIconType="line" name="formData.daily_budget" wire:model="formData.daily_budget" labelText="{{ __('Daily budget (USD)') }}" inputType="number" :isReadonly="$upsertType === 'edit' || $revisionId" step="0.01" min="{{ $dailyBudgetMinimum }}" />
@else
    <x-form.text-input labelIcon="coins-stacked-01" labelIconType="line" name="formData.price_per_view" wire:model="formData.price_per_view" labelText="{{ __('business/ads.builder.bid') }}" inputType="number" step="0.01" min="{{ config('ads.price_per_view_limits.min') }}" max="{{ config('ads.price_per_view_limits.max') }}" />
@endif
</div>
@if($fixedViewBudget)
    @if($canChooseBillingMode)
        <div>
            <label for="ad-billing-mode" class="ad-field-label">{{ __('Billing mode') }}</label>
            <select id="ad-billing-mode" class="ad-text-input" wire:model="formData.billing_mode" aria-describedby="ad-billing-help">
                <option value="view">{{ __('Per viewable impression') }} · {{ \App\Support\Num::currency(config('ads.price_per_view'), 'USD') }}</option>
                <option value="click">{{ __('Per qualified ad button click') }} · {{ \App\Support\Num::currency(config('ads.price_per_click'), 'USD') }}</option>
            </select>
            <p id="ad-billing-help" class="ad-help">{{ __('Only the selected event is charged. Likes, comments and shares are free.') }}</p>
            <x-ads.error field="formData.billing_mode" />
        </div>
    @else
        <p class="ad-help">{{ ($formData['billing_mode'] ?? 'view') === 'click' ? __('Rate per qualified ad button click') : __('Rate per viewable impression') }} · {{ \App\Support\Num::currency($fixedRateCents / 100, 'USD') }}</p>
    @endif
@else
<p class="ad-help">{{ __('business/ads.form.price_per_view_helper', ['min' => config('ads.price_per_view_limits.min'), 'max' => config('ads.price_per_view_limits.max')]) }}</p>
@endif
<x-ads.picker field="target_category" :value="$formData['target_category']" :label="__('business/ads.form.target_category')" icon="users-01"
    :options="['' => __('business/ads.form.target_category_placeholder')] + __('business/ads.form.target_categories')"
    :icons="['business' => 'briefcase-01', 'education' => 'book-open-01', 'fashion' => 'shopping-bag-03',
        'health' => 'shield-02', 'jobs' => 'briefcase-01', 'technology' => 'monitor-03', 'travel' => 'pin-02']" />
<div x-data="{ topic: '' }"><label for="ad-topic" class="ad-field-label"><x-ads.icon name="tag-03" type="line" />{{ __('business/ads.form.detailed_targeting') }}</label>
<div class="ad-topic-input"><input id="ad-topic" type="text" x-model="topic" maxlength="320" x-on:keydown.enter.prevent="if(topic.trim()) { $wire.addTargetTopic(topic); topic = ''; }" placeholder="{{ __('business/ads.form.detailed_targeting_placeholder') }}" aria-describedby="ad-topic-help">
<button type="button" class="ad-button" x-on:click="if(topic.trim()) { $wire.addTargetTopic(topic); topic = ''; }"><x-ads.icon name="plus" type="solid" /><span>{{ __('business/ads.builder.add') }}</span></button></div>
<p id="ad-topic-help" class="ad-help">{{ __('business/ads.builder.topics_help') }}</p>
@if($suggestedTopics)
    <div class="ad-chips" aria-label="{{ __('Suggested topics') }}">
        @foreach($suggestedTopics as $suggestedTopic)
            <button type="button" class="ad-button" wire:click="addTargetTopic(@js($suggestedTopic))"
                aria-label="{{ __('Add suggested topic :topic', ['topic' => $suggestedTopic]) }}">
                {{ $suggestedTopic }}
            </button>
        @endforeach
    </div>
@endif
<div class="ad-chips">@foreach($targetTopicChips as $topic)<span wire:key="ad-topic-{{ md5($topic) }}">{{ $topic }}<button type="button" wire:click="removeTargetTopic(@js($topic))" aria-label="{{ __('business/ads.form.remove_target_topic', ['topic' => $topic]) }}" title="{{ __('business/ads.form.remove_target_topic', ['topic' => $topic]) }}"><span class="ad-icon" aria-hidden="true"><x-ui-icon name="x-close" type="line" /></span></button></span>@endforeach</div>
<x-ads.error field="targetTopicChips" /><x-ads.error field="formData.target_topics" /></div>

@endif
<details class="ad-subsection">
    <summary class="ad-field-label">{{ __('Advanced audience') }}</summary>
    <p class="ad-help">{{ __('Leave fields empty for broad delivery. Age and gender filters apply to adults who allow personalized ads. Jobs use contextual delivery.') }}</p>
    <div class="ad-field-grid">
        @foreach(['country' => __('Country code'), 'city' => __('City'), 'language' => __('Language code')] as $field => $label)
            <x-form.text-input :name="'formData.campaign_audience.'.$field" wire:model="formData.campaign_audience.{{ $field }}" :labelText="$label" />
        @endforeach
        <label>
            <span class="ad-field-label">{{ __('Adult age group') }}</span>
            <select class="ad-text-input" wire:model="formData.campaign_audience.age_band">
                <option value="">{{ __('Any age group') }}</option>
                @foreach(['18-24', '25-34', '35-44', '45-54', '55-64', '65+'] as $band)
                    <option value="{{ $band }}">{{ $band }}</option>
                @endforeach
            </select>
            <x-ads.error field="formData.campaign_audience.age_band" />
        </label>
        <label>
            <span class="ad-field-label">{{ __('Gender') }}</span>
            <select class="ad-text-input" wire:model="formData.campaign_audience.gender">
                <option value="">{{ __('Any gender') }}</option>
                <option value="female">{{ __('Women') }}</option>
                <option value="male">{{ __('Men') }}</option>
            </select>
            <x-ads.error field="formData.campaign_audience.gender" />
        </label>
    </div>
</details>
