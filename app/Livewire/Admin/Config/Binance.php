<?php

namespace App\Livewire\Admin\Config;

use App\Services\Payment\Binance\BinanceDepositService;
use App\Settings\Acquiring\BinanceSettings;
use Livewire\Component;

class Binance extends Component
{
    public array $formData = [];

    public function mount(): void
    {
        $settings = app(BinanceSettings::class);
        foreach (['name', 'status', 'address'] as $key) {
            $this->formData[$key] = $settings->{'binance_'.$key};
        }
        $this->formData['address_confirmed'] = false;
        if ($settings->binance_coin !== 'USDT') $this->formData['status'] = false;
    }

    public function submitForm()
    {
        abort_unless(auth()->user()?->isAdmin() || auth()->user()?->isRoot(), 403);
        $this->formData['address'] = trim($this->formData['address'] ?? '');
        $this->validate([
            'formData.name' => ['required', 'string', 'max:100'],
            'formData.status' => ['required', 'boolean'],
            'formData.address_confirmed' => ['accepted_if:formData.status,true'],
            'formData.address' => ['bail', 'required_if:formData.status,true', 'nullable', 'string',
                function ($attribute, $value, $fail) {
                    if (! BinanceDepositService::validAddress($value)) $fail(__('binance.invalid_address'));
                }],
        ], messages: [
            'formData.address.required_if' => __('binance.invalid_address'),
            'formData.address_confirmed.accepted_if' => __('binance.confirm_address'),
        ]);
        if ($this->formData['status'] && (float) config('wallet.deposit.max_amount', 1000000) < 5) {
            $this->addError('formData.status', __('binance.invalid_maximum'));
            return;
        }
        $settings = app(BinanceSettings::class);
        $settings->binance_coin = 'USDT';
        $settings->binance_usd_rate = '1';
        foreach (['name', 'status', 'address'] as $key) {
            $settings->{'binance_'.$key} = $this->formData[$key];
        }
        $settings->save();
        return redirect()->route('admin.acquiring.edit', 'binance')->with('binance_notice', __('binance.settings_saved'));
    }

    public function render() { return view('livewire.admin.config.binance'); }
}
