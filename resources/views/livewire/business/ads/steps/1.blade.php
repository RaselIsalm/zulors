<fieldset><legend class="ad-field-label">{{ __('business/ads.form.source_type') }}</legend>
<div class="ad-options">
@foreach(['creative' => 'create_new_ad', 'post' => 'boost_post'] as $value => $label)
<button type="button" class="ad-choice {{ $formData['source_type'] === $value ? 'is-selected' : '' }}" wire:click="setSourceType('{{ $value }}')" aria-pressed="{{ $formData['source_type'] === $value ? 'true' : 'false' }}">
<span class="ad-icon" aria-hidden="true"><x-ui-icon :name="$value === 'creative' ? 'image-05' : 'file-02'" type="line" /></span>
<span><strong>{{ __('business/ads.form.' . $label) }}</strong><small>{{ __('business/ads.form.' . $label . '_helper') }}</small></span></button>
@endforeach
</div></fieldset>
@if($formData['source_type'] === 'creative')
<x-form.text-input name="formData.title" wire:model.blur="formData.title" labelText="{{ __('business/ads.builder.campaign_title') }}" inputType="text" maxlength="120">
 <x-slot:feedbackInfo>{{ __('business/ads.builder.campaign_title_help') }}</x-slot:feedbackInfo>
</x-form.text-input>
@endif
<x-form.native-select name="formData.objective" wire:model.live="formData.objective" label="{{ __('business/ads.form.objective') }}">@foreach(__('business/ads.form.objectives') as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</x-form.native-select>
<fieldset><legend class="ad-field-label">{{ __('business/ads.form.placements') }} *</legend><div class="ad-options ad-placement-options">
@foreach(['feed', 'reels', 'sidebar'] as $placement)<label class="ad-choice"><input type="checkbox" wire:model.live="formData.placement_flags" value="{{ $placement }}"><span>{{ __('business/ads.form.' . $placement) }}</span></label>@endforeach
</div><x-ads.error field="formData.placement_flags" /></fieldset>
