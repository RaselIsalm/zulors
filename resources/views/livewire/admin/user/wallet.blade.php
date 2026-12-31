<form wire:submit.prevent="submitForm" enctype="multipart/form-data">
    @csrf
    <x-form.group>
        <div class="mb-4 rounded-lg border border-bord-pr bg-fill-fv p-3 text-lab-pr">
            <p class="tabular-nums">{{ __('admin/users.form.wallet_balance') }} · {{ number_format($posted, 2) }} {{ $walletCurrency }}</p>
            <p class="mt-1 font-semibold tabular-nums">{{ __('admin/users.form.wallet_available') }} · {{ number_format($available, 2) }} {{ $walletCurrency }}</p>
        </div>
        <div class="mb-4 flex flex-wrap gap-2 text-lab-pr">
            @foreach (['add' => '+', 'subtract' => '−'] as $action => $symbol)
                <label class="relative cursor-pointer">
                    <input type="radio" name="operation" wire:model="operation" value="{{ $action }}" class="peer sr-only">
                    <span class="inline-flex min-h-11 items-center gap-2 rounded-lg border border-edge-pr bg-bg-pr px-3 py-2 font-medium
                        hover:bg-fill-fv peer-checked:border-brand-900 peer-checked:bg-badge-pr
                        peer-focus-visible:outline-2 peer-focus-visible:outline-offset-2 peer-focus-visible:outline-brand-900">
                        <span aria-hidden="true">{{ $symbol }}</span>
                        {{ __('admin/users.form.wallet_'.$action) }}
                    </span>
                </label>
            @endforeach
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
