<fieldset>
    <legend class="ad-field-label"><x-ads.icon name="briefcase-01" type="line" />{{ __('business/ads.form.source_type') }}</legend>
    <div class="ad-options">
        @foreach(['creative' => 'create_new_ad', 'post' => 'boost_post'] as $value => $label)
            @php($selected = $formData['source_type'] === $value)
            <button type="button" class="ad-choice" x-on:click="setSource(@js($value))" x-bind:aria-pressed="String(!$wire.formData.product_mode && $wire.formData.source_type === @js($value))" aria-pressed="{{ $selected ? 'true' : 'false' }}">
                <x-ads.icon :name="$value === 'creative' ? 'image-05' : 'announcement-03'" type="line" class="ad-choice-icon" />
                <span class="ad-choice-text">{{ __('business/ads.form.' . $label) }}<small>{{ __('business/ads.form.' . $label . '_helper') }}</small></span>
                <x-ads.icon name="check-circle" type="line" class="ad-choice-check" />
            </button>
        @endforeach
        @if(config('ads.campaign_product_ads'))
            <button type="button" class="ad-choice" x-on:click="setSource('product')" x-bind:aria-pressed="String(Boolean($wire.formData.product_mode))">
                <x-ads.icon name="shopping-bag-03" type="line" class="ad-choice-icon" />
                {{ __('Promote product') }}
            </button>
        @endif
    </div>
</fieldset>

<div class="ad-campaign-fields">
    <x-ads.picker field="objective" :value="$formData['objective']" :label="__('business/ads.form.objective')" icon="cursor-02"
        :options="__('business/ads.form.objectives')"
        :icons="['traffic' => 'cursor-02', 'message' => 'message-chat-circle', 'booking' => 'calendar-01', 'offer' => 'tag-03', 'awareness' => 'announcement-03']"
        :descriptions="[
            'traffic' => __('Measure visits and CTA clicks.'),
            'message' => __('Measure first conversations started by this ad.'),
            'booking' => __('Measure verified bookings when available.'),
            'offer' => __('Measure verified offer redemptions when available.'),
            'awareness' => __('Measure people reached and video completions.'),
        ]" />
    <button type="button" class="ad-button ad-goal-template" x-on:click="applyGoalTemplate()">{{ __('Use goal template') }}</button>
</div>
