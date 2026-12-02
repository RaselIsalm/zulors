<p class="ad-notice">{{ __('business/ads.builder.timezone', ['zone' => config('app.timezone', 'UTC'), 'offset' => now(config('app.timezone', 'UTC'))->format('P')]) }}</p>
<div class="ad-field-grid">
<x-form.text-input name="formData.start_at" wire:model.blur="formData.start_at" labelText="{{ __('business/ads.form.start_at') }}" inputType="datetime-local" >

</x-form.text-input>
<x-form.text-input name="formData.end_at" wire:model.blur="formData.end_at" labelText="{{ __('business/ads.form.end_at') }}" inputType="datetime-local" >

</x-form.text-input>
</div><p class="ad-help">{{ __('business/ads.builder.schedule_help') }}</p>
<x-form.text-input name="formData.frequency_cap" wire:model.blur="formData.frequency_cap" labelText="{{ __('business/ads.form.frequency_cap') }}" inputType="number" min="1" max="100">
 <x-slot:feedbackInfo>{{ __('business/ads.builder.frequency_help') }}</x-slot:feedbackInfo>
</x-form.text-input>
