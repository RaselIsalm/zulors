<fieldset class="ad-subsection">
    <legend class="ad-field-label"><x-ads.icon name="grid-01" type="line" />{{ __('business/ads.form.placements') }} *</legend>
    <div class="ad-options ad-placement-options">
        @foreach(\App\Services\Ad\AdDeliveryService::placements() as $placement)
            @php($icon = ['feed' => 'file-02', 'reels' => 'film-02', 'sidebar' => 'layout-alt-02', 'stories' => 'film-02', 'marketplace' => 'shopping-bag-03', 'jobs' => 'briefcase-01'][$placement])
            <label class="ad-choice">
                <x-ads.icon :name="$icon" type="line" class="ad-choice-icon" />
                <span class="ad-choice-text">
                    <span class="ad-placement-title" id="ad-placement-{{ $placement }}-title">{{ __('business/ads.form.' . $placement) }}</span>
                    @if(in_array($placement, ['marketplace', 'jobs'], true))
                        <small id="ad-placement-{{ $placement }}-help">{{ __('Requires an active Zulors listing URL in Content & CTA.') }}</small>
                    @elseif($placement !== 'stories')
                        <small id="ad-placement-{{ $placement }}-help" x-text="placementReady(@js($placement)) ? @js(__('Ready')) : @js($placement === 'reels' ? __('Needs a ready Reels video') : __('Needs a ready creative'))"></small>
                    @endif
                </span>
                <input type="checkbox" name="formData.placement_flags" wire:model="formData.placement_flags" value="{{ $placement }}"
                    aria-labelledby="ad-placement-{{ $placement }}-title" @if($placement !== 'stories') aria-describedby="ad-placement-{{ $placement }}-help" @endif
                    x-bind:disabled="$wire.formData.product_mode && @js($placement !== 'feed')">
            </label>
        @endforeach
    </div>
    <button type="button" class="ad-button" x-on:click="addReadyPlacements()">{{ __('Add recommended placements') }}</button>
    <x-ads.error field="formData.placement_flags" />
</fieldset>
@if($fixedBudget)
    @include('livewire.business.ads.steps.audience-bangladesh')
@else
<div class="ad-field-grid">
<x-form.text-input labelIcon="wallet-03" labelIconType="line" name="formData.total_budget" wire:model="formData.total_budget" labelText="{{ __('business/ads.builder.budget') }}" inputType="number" :isReadonly="$upsertType === 'edit' || $revisionId" step="0.01" min="{{ config('ads.ad.validation.total_budget.min') }}" max="{{ config('ads.ad.validation.total_budget.max') }}">
 <x-slot:feedbackInfo>{{ __('business/ads.form.budget_helper') }}</x-slot:feedbackInfo>
</x-form.text-input>
<x-form.text-input labelIcon="coins-stacked-01" labelIconType="line" name="formData.price_per_view" wire:model="formData.price_per_view" labelText="{{ __('business/ads.builder.bid') }}" inputType="number" step="0.01" min="{{ config('ads.price_per_view_limits.min') }}" max="{{ config('ads.price_per_view_limits.max') }}">

</x-form.text-input>
</div>
<p class="ad-help">{{ __('business/ads.form.price_per_view_helper', ['min' => config('ads.price_per_view_limits.min'), 'max' => config('ads.price_per_view_limits.max')]) }}</p>
<x-ads.picker field="target_category" :value="$formData['target_category']" :label="__('business/ads.form.target_category')" icon="users-01"
    :options="['' => __('business/ads.form.target_category_placeholder')] + __('business/ads.form.target_categories')"
    :icons="['business' => 'briefcase-01', 'education' => 'book-open-01', 'fashion' => 'shopping-bag-03',
        'health' => 'shield-02', 'jobs' => 'briefcase-01', 'technology' => 'monitor-03', 'travel' => 'pin-02']" />
<div x-data="{ topic: '' }"><label for="ad-topic" class="ad-field-label"><x-ads.icon name="tag-03" type="line" />{{ __('business/ads.form.detailed_targeting') }}</label>
<div class="ad-topic-input"><input id="ad-topic" type="text" x-model="topic" maxlength="320" x-on:keydown.enter.prevent="if(topic.trim()) { $wire.addTargetTopic(topic); topic = ''; }" placeholder="{{ __('business/ads.form.detailed_targeting_placeholder') }}" aria-describedby="ad-topic-help">
<button type="button" class="ad-button" x-on:click="if(topic.trim()) { $wire.addTargetTopic(topic); topic = ''; }"><x-ads.icon name="plus" type="solid" />{{ __('business/ads.builder.add') }}</button></div>
<p id="ad-topic-help" class="ad-help">{{ __('business/ads.builder.topics_help') }}</p>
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
