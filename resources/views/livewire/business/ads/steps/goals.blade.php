@php
    $goalDescriptions = [
        'traffic' => __('Measure visits and CTA clicks.'),
        'message' => __('Measure first conversations started by this ad.'),
        'booking' => __('Measure verified bookings when available.'),
        'offer' => __('Measure verified offer redemptions when available.'),
        'awareness' => __('Measure people reached and video completions.'),
    ];
@endphp
<fieldset class="ad-goals" x-show="visibleStep === 1" @if($currentStep !== 1) style="display:none" @endif>
    <legend class="ad-field-label">{{ __('business/ads.form.objective') }}</legend>
    <div class="ad-options" id="ad-picker-objective">
        @foreach(__('business/ads.form.objectives') as $goal => $label)
            <button type="button" class="ad-choice" :aria-pressed="String($wire.formData.objective === @js($goal))"
                x-on:click="$wire.$set('formData.objective', @js($goal), false); markDirty()">
                <span class="ad-choice-text">{{ $label }}<small>{{ $goalDescriptions[$goal] ?? '' }}</small></span>
            </button>
        @endforeach
    </div>
    <x-ads.error field="formData.objective" />
    <details class="ad-subsection">
        <summary>{{ __('Drafts and templates') }}</summary>
        <div class="ad-options">
            <a class="ad-button" href="{{ route('business.ads.index', ['type' => 'draft']) }}">{{ __('Saved Drafts') }}</a>
            <button type="button" class="ad-button" x-on:click="applyGoalTemplate()">{{ __('Use goal template') }}</button>
        </div>
    </details>
</fieldset>
