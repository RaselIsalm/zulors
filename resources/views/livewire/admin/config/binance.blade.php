<div>
    <h2 class="text-title-3 font-semibold mb-4">{{ __('binance.admin_title') }}</h2>
    @if(session('binance_notice'))<p role="status" class="mb-4">{{ session('binance_notice') }}</p>@endif
    <p class="text-par-m text-lab-sc mb-6">{{ __('binance.admin_intro') }}</p>
    <form wire:submit="submitForm">
        <x-form.group><x-form.text-input labelText="{{ __('binance.provider_name') }}" wire:model="formData.name" name="formData.name" /></x-form.group>
        <x-form.group><x-form.switcher labelText="{{ __('binance.enabled') }}" wire:model="formData.status" name="formData.status" /></x-form.group>
        <p class="text-par-m mb-6"><strong>USDT · BSC (BEP20)</strong><br>{{ __('binance.fixed_policy') }}</p>
        <x-form.group><x-form.text-input labelText="{{ __('binance.address') }}" wire:model="formData.address" name="formData.address"><x-slot:feedbackInfo>{{ __('binance.qr_helper') }}</x-slot:feedbackInfo></x-form.text-input></x-form.group>
        <x-form.group>
            <label class="flex gap-2"><input type="checkbox" wire:model="formData.address_confirmed"><span>{{ __('binance.confirm_address') }}</span></label>
            @error('formData.address_confirmed')<p role="alert">{{ $message }}</p>@enderror
        </x-form.group>
        @if((float) config('wallet.deposit.max_amount', 1000000) < 5)<p role="alert">{{ __('binance.invalid_maximum') }}</p>@endif
        <x-ui.buttons.pill type="submit" size="sm" btnText="{{ __('buttons.save_changes') }}" />
    </form>
    <div class="mt-8 border-t border-edge-pr pt-6">
        <h3 class="font-semibold mb-2">{{ __('binance.connection_title') }}</h3>
        @if(config('binance.mail_checkout'))
            <p class="text-par-m text-lab-sc mb-3">{{ __('binance.inbox_help') }}</p>
            <a class="underline" href="{{ route('admin.binance.notices') }}">{{ __('binance.inbox_title') }}</a>
        @else
            <p class="text-par-m text-lab-sc mb-3">{{ __('binance.connections_pending') }}</p>
            <p class="text-par-m mb-3">{{ __('binance.gmail_helper') }}</p>
            <a class="underline" href="{{ route('admin.payments.index') }}">{{ __('binance.review_payments') }}</a>
        @endif
    </div>
</div>
