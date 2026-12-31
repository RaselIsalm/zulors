<form wire:submit.prevent="submitForm" enctype="multipart/form-data">
    @csrf
    <x-form.group>
        <div class="mb-4 space-y-2">
            <p>{{ __('admin/users.form.wallet_balance') }} · {{ number_format($posted, 2) }} {{ $walletCurrency }}</p>
            <p class="font-medium">{{ __('admin/users.form.wallet_available') }} · {{ number_format($available, 2) }} {{ $walletCurrency }}</p>
            <div class="flex flex-wrap gap-4 py-2">
                @foreach (['add', 'subtract'] as $action)
                    <label class="inline-flex cursor-pointer items-center gap-2">
                        <input type="radio" name="operation" wire:model="operation" value="{{ $action }}">
                        {{ __('admin/users.form.wallet_'.$action) }}
                    </label>
                @endforeach
            </div>
        </div>
        <x-form.text-input
            labelText="{{ __('admin/users.form.wallet_amount') }}, {{ $walletCurrency }}"
            type="text" inputmode="decimal"
            wire:model="walletBalance"
            name="walletBalance">
            <x-slot:feedbackInfo>
                {{ __('admin/users.form.wallet_balance_helper') }}
            </x-slot:feedbackInfo>
        </x-form.text-input>
    </x-form.group>
    <x-form.group>
        <x-form.text-input
            labelText="{{ __('admin/users.form.ads_reward_credit') }}, {{ $walletCurrency }}"
            type="text"
            wire:model="adsRewardCredit"
            name="adsRewardCredit">
            <x-slot:feedbackInfo>
                {{ __('admin/users.form.ads_reward_credit_helper') }}
            </x-slot:feedbackInfo>
        </x-form.text-input>
    </x-form.group>
    <x-form.group>
        <x-form.switcher
            labelText="{{ __('admin/users.form.ads_reward_active') }}"
            wire:model="adsRewardActive"
            name="adsRewardActive">
        </x-form.switcher>
    </x-form.group>

    <x-ui.buttons.pill size="sm" type="submit" btnText="{{ __('buttons.save_changes') }}"></x-ui.buttons.pill>
</form>
