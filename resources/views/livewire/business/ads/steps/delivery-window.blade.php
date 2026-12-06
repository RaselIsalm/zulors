<fieldset class="ad-subsection">
    <legend class="ad-field-label">{{ __('Delivery days and hours') }}</legend>
    <div class="ad-options">
        @foreach(\App\Services\Ad\CampaignDeliverySchedule::DAYS as $day => $label)
            <label>
                <input type="checkbox" name="formData.delivery_schedule.days" value="{{ $day }}"
                    :checked="($wire.formData.delivery_schedule.days || []).map(Number).includes({{ $day }})"
                    x-on:change="setDeliveryDay({{ $day }}, $event.target.checked)">
                {{ __($label) }}
            </label>
        @endforeach
    </div>
    <p class="ad-help">{{ __('Leave days empty to allow delivery every day. Leave both times empty to allow delivery all day.') }}</p>
    <div class="ad-field-grid">
        <label class="ad-field-label">{{ __('From') }} <input type="time" name="formData.delivery_schedule.from" wire:model="formData.delivery_schedule.from"></label>
        <label class="ad-field-label">{{ __('Until') }} <input type="time" name="formData.delivery_schedule.until" wire:model="formData.delivery_schedule.until"></label>
    </div>
    <x-ads.error field="formData.delivery_schedule.from" />
    <x-ads.error field="formData.delivery_schedule.until" />
</fieldset>
