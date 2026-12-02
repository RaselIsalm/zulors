<fieldset>
    <legend class="ad-field-label"><x-ads.icon name="briefcase-01" type="line" />{{ __('business/ads.form.source_type') }}</legend>
    <div class="ad-options">
        @foreach(['creative' => 'create_new_ad', 'post' => 'boost_post'] as $value => $label)
            @php($selected = $formData['source_type'] === $value)
            <button type="button" class="ad-choice" x-on:click="$wire.$set('formData.source_type', @js($value), false)" x-bind:aria-pressed="String($wire.formData.source_type === @js($value))" aria-pressed="{{ $selected ? 'true' : 'false' }}">
                <x-ads.icon :name="$value === 'creative' ? 'image-05' : 'announcement-03'" type="line" class="ad-choice-icon" />
                <span class="ad-choice-text">{{ __('business/ads.form.' . $label) }}<small>{{ __('business/ads.form.' . $label . '_helper') }}</small></span>
                <x-ads.icon name="check-circle" type="line" class="ad-choice-check" />
            </button>
        @endforeach
    </div>
</fieldset>

<div class="ad-campaign-fields" x-bind:class="{ 'ad-field-grid': $wire.formData.source_type === 'creative' }">
    <div x-show="$wire.formData.source_type === 'creative'" @if($formData['source_type'] !== 'creative') style="display:none" @endif>
        <x-form.text-input labelIcon="file-02" labelIconType="line" name="formData.title" wire:model="formData.title" labelText="{{ __('business/ads.builder.campaign_title') }}" maxlength="120" placeholder="{{ __('business/ads.form.title_placeholder') }}">
            <x-slot:feedbackInfo>{{ __('business/ads.builder.campaign_title_help') }}</x-slot:feedbackInfo>
        </x-form.text-input>
    </div>
    <x-ads.picker field="objective" :value="$formData['objective']" :label="__('business/ads.form.objective')" icon="cursor-02"
        :options="__('business/ads.form.objectives')"
        :icons="['traffic' => 'cursor-02', 'message' => 'message-chat-circle', 'booking' => 'calendar-01', 'offer' => 'tag-03', 'awareness' => 'announcement-03']" />
</div>

<fieldset>
    <legend class="ad-field-label"><x-ads.icon name="grid-01" type="line" />{{ __('business/ads.form.placements') }} *</legend>
    <div class="ad-options ad-placement-options">
        @foreach(['feed' => 'file-02', 'reels' => 'film-02', 'sidebar' => 'layout-alt-02'] as $placement => $icon)
            <label class="ad-choice">
                <x-ads.icon :name="$icon" type="line" class="ad-choice-icon" />
                <span class="ad-choice-text">{{ __('business/ads.form.' . $placement) }}</span>
                <input type="checkbox" name="formData.placement_flags" wire:model="formData.placement_flags" value="{{ $placement }}">
            </label>
        @endforeach
    </div>
    <x-ads.error field="formData.placement_flags" />
</fieldset>
