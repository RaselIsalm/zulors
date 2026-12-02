<p class="ad-notice ad-inline-note"><x-ads.icon name="calendar-01" type="line" /><span>{{ __('business/ads.builder.timezone', ['zone' => config('app.timezone', 'UTC'), 'offset' => now(config('app.timezone', 'UTC'))->format('P')]) }}</span></p>
<div class="ad-field-grid">
<x-form.text-input labelIcon="calendar-01" labelIconType="line" name="formData.start_at" wire:model="formData.start_at" labelText="{{ __('business/ads.form.start_at') }}" inputType="datetime-local" >

</x-form.text-input>
<x-form.text-input labelIcon="calendar-01" labelIconType="line" name="formData.end_at" wire:model="formData.end_at" labelText="{{ __('business/ads.form.end_at') }}" inputType="datetime-local" >

</x-form.text-input>
</div><p class="ad-help">{{ __('business/ads.builder.schedule_help') }}</p>
<x-form.text-input labelIcon="settings-01" labelIconType="line" name="formData.frequency_cap" wire:model="formData.frequency_cap" labelText="{{ __('business/ads.form.frequency_cap') }}" inputType="number" min="1" max="100">
 <x-slot:feedbackInfo>{{ __('business/ads.builder.frequency_help') }}</x-slot:feedbackInfo>
</x-form.text-input>
