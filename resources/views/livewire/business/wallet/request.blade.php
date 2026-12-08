<form wire:submit.prevent="submitForm" class="space-y-4">
    @csrf

    <x-form.group>
        <x-form.text-input
            labelText="{{ __('business/wallet.form.amount') }}"
            wire:model="formData.amount"
            inputType="number"
            inputmode="decimal"
            step="0.01"
            name="formData.amount"
            placeholder="{{ __('business/wallet.form.amount_placeholder') }}">
            <x-slot:feedbackInfo>
                {{ __('business/wallet.form.amount_helper') }}
            </x-slot:feedbackInfo>
        </x-form.text-input>
    </x-form.group>
    <div>
        <x-form.label for="withdrawal-method">{{ __('business/wallet.form.payment_method') }}</x-form.label>
        <select id="withdrawal-method" wire:model="formData.payment_method"
            class="block min-h-11 w-full rounded-lg border border-bord-pr bg-input-pr px-3 py-2 text-par-m text-lab-pr focus-visible:outline-2 focus-visible:outline-brand-900"
            aria-invalid="{{ $errors->has('formData.payment_method') ? 'true' : 'false' }}"
            @error('formData.payment_method') aria-describedby="withdrawal-method-error" @enderror>
            <option value="">{{ __('business/wallet.form.payment_method_placeholder') }}</option>
            @foreach($cashoutMethods as $method)
                <option value="{{ $method['key'] }}">{{ $method['value'] }}</option>
            @endforeach
        </select>
        @error('formData.payment_method')
            <div id="withdrawal-method-error" class="mt-2" role="alert"><x-form.valerr>{{ $message }}</x-form.valerr></div>
        @enderror
    </div>
    <x-form.group>
        <x-form.text-input
            labelText="{{ __('business/wallet.form.credentials') }}"
            wire:model="formData.credentials"
            placeholder="{{ __('business/wallet.form.credentials_placeholder') }}"
            :asText="true"
            name="formData.credentials">
            <x-slot:feedbackInfo>
                {{ __('business/wallet.form.credentials_helper') }}
            </x-slot:feedbackInfo>
        </x-form.text-input>
    </x-form.group>

    <x-form.group>
        <x-form.text-input
            labelText="{{ __('business/wallet.form.reviewer_notes') }}"
            wire:model="formData.reviewer_notes"
            :asText="true"
            placeholder="{{ __('business/wallet.form.reviewer_notes_placeholder') }}"
            name="formData.reviewer_notes">
            <x-slot:feedbackInfo>
                {{ __('business/wallet.form.reviewer_notes_helper') }}
            </x-slot:feedbackInfo>
        </x-form.text-input>
    </x-form.group>

    <div class="flex flex-wrap justify-end gap-2 border-t border-bord-pr pt-3">
        <a href="{{ route('business.wallet.cashouts') }}" class="inline-flex min-h-11 items-center rounded-lg px-3 py-2 text-par-m text-lab-pr2 hover:bg-fill-fv focus-visible:outline-2 focus-visible:outline-brand-900">
            {{ __('api/labels.cancel') }}
        </a>
        <button type="submit" wire:loading.attr="disabled" wire:target="submitForm"
            class="inline-flex min-h-11 items-center gap-2 rounded-lg border border-bord-pr bg-fill-qt px-3 py-2 text-par-m text-lab-pr hover:bg-fill-tr focus-visible:outline-2 focus-visible:outline-brand-900 disabled:opacity-50">
            <span class="size-4" aria-hidden="true"><x-ui-icon name="credit-card-up" type="line" /></span>
            <span wire:loading.remove wire:target="submitForm">{{ __('buttons.submit_request') }}</span>
            <span wire:loading wire:target="submitForm">{{ __('api/labels.loading') }}</span>
        </button>
    </div>
</form>
