<div class="ad-subsection" x-data="{ manual: !($wire.formData.placement_flags?.length === 1 && $wire.formData.placement_flags[0] === 'feed') }">
    <p class="ad-field-label">{{ __('Placement mode') }}</p>
    <div class="ad-options">
        <button type="button" class="ad-button" x-bind:aria-pressed="String(!manual)"
            x-on:click="manual = false; $wire.$set('formData.placement_flags', ['feed'], false)">{{ __('Recommended') }}</button>
        <button type="button" class="ad-button" x-bind:aria-pressed="String(manual)"
            x-on:click="manual = true">{{ __('Manual') }}</button>
    </div>
    <p class="ad-help" x-show="!manual">{{ __('Feed is available for eligible creatives.') }}</p>
    <div x-show="manual"><fieldset>
    <legend class="ad-field-label"><x-ads.icon name="grid-01" type="line" />{{ __('business/ads.form.placements') }} *</legend>
    <div class="ad-options ad-placement-options">
        @foreach(['feed' => 'file-02', 'reels' => 'film-02', 'sidebar' => 'layout-alt-02', ...(config('ads.campaign_story_ads') ? ['stories' => 'film-02'] : [])] as $placement => $icon)
            <label class="ad-choice">
                <x-ads.icon :name="$icon" type="line" class="ad-choice-icon" />
                <span class="ad-choice-text">{{ __('business/ads.form.' . $placement) }}</span>
                <input type="checkbox" name="formData.placement_flags" wire:model="formData.placement_flags" value="{{ $placement }}" x-bind:disabled="$wire.formData.product_mode && @js($placement !== 'feed')">
            </label>
        @endforeach
    </div>
    <x-ads.error field="formData.placement_flags" />
</fieldset>
    </div>
</div>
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
