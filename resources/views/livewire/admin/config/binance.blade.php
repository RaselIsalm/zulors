<div>
    <h2 class="text-title-3 font-semibold mb-4">{{ __('binance.admin_title') }}</h2>
    @if(session('binance_notice'))<p role="status" class="mb-4">{{ session('binance_notice') }}</p>@endif
    <p class="text-par-m text-lab-sc mb-6">{{ __('binance.admin_intro') }}</p>
    <form wire:submit="submitForm">
        <x-form.group><x-form.text-input labelText="{{ __('binance.provider_name') }}" wire:model="formData.name" name="formData.name" /></x-form.group>
        <x-form.group><x-form.switcher labelText="{{ __('binance.enabled') }}" wire:model="formData.status" name="formData.status" /></x-form.group>
        <x-form.group>
            <label for="binance-coin" class="block mb-2">{{ __('binance.coin') }}</label>
            <select id="binance-coin" wire:model="formData.coin" class="w-full rounded-lg border p-3 bg-bg-pr text-lab-pr">
                <option value="BNB">BNB</option><option value="USDT">USDT</option>
            </select>
            @error('formData.coin')<p role="alert">{{ $message }}</p>@enderror
        </x-form.group>
        <p class="text-par-m mb-6">{{ __('binance.fixed_network') }}: <strong>BSC (BEP20)</strong></p>
        <x-form.group><x-form.text-input labelText="{{ __('binance.address') }}" wire:model="formData.address" name="formData.address"><x-slot:feedbackInfo>{{ __('binance.qr_helper') }}</x-slot:feedbackInfo></x-form.text-input></x-form.group>
        <x-form.group><x-form.text-input labelText="{{ __('binance.usd_rate_label') }}" wire:model="formData.usd_rate" name="formData.usd_rate"><x-slot:feedbackInfo>{{ __('binance.rate_helper') }}</x-slot:feedbackInfo></x-form.text-input></x-form.group>
        <x-ui.buttons.pill type="submit" size="sm" btnText="{{ __('buttons.save_changes') }}" />
    </form>
    <div class="mt-8 border-t border-edge-pr pt-6">
        <h3 class="font-semibold mb-2">{{ __('binance.connection_title') }}</h3>
        <p class="text-par-m text-lab-sc mb-3">{{ __('binance.connections_pending') }}</p>
        <p class="text-par-m mb-3">{{ __('binance.gmail_helper') }}</p>
        <a class="underline" href="{{ route('admin.payments.index') }}">{{ __('binance.review_payments') }}</a>
    </div>
</div>
