<?php

namespace App\Livewire\Admin\Config;

use App\Services\Payment\Binance\BinanceDepositService;
use App\Settings\Acquiring\BinanceSettings;
use Livewire\Component;
use Brick\Math\BigDecimal;

class Binance extends Component
{
    public array $formData = [];

    public function mount(): void
    {
        $settings = app(BinanceSettings::class);
        foreach (['name', 'status', 'coin', 'address', 'usd_rate'] as $key) {
            $this->formData[$key] = $settings->{'binance_'.$key};
        }
    }

    public function submitForm()
    {
        abort_unless(auth()->user()?->isAdmin() || auth()->user()?->isRoot(), 403);
        $this->formData['address'] = trim($this->formData['address'] ?? '');
        $this->formData['usd_rate'] = trim($this->formData['usd_rate'] ?? '');
        $this->validate([
            'formData.name' => ['required', 'string', 'max:100'],
            'formData.status' => ['required', 'boolean'],
            'formData.coin' => ['required', 'in:BNB,USDT'],
            'formData.address' => ['bail', 'required_if:formData.status,true', 'nullable', 'string',
                function ($attribute, $value, $fail) {
                    if (! BinanceDepositService::validAddress($value)) $fail(__('binance.invalid_address'));
                }],
            'formData.usd_rate' => ['bail', 'required_if:formData.status,true', 'nullable', 'string',
                'regex:/^(?:0|[1-9]\d{0,8})(?:\.\d{1,8})?$/D',
                function ($attribute, $value, $fail) {
                    if (! BigDecimal::of($value)->isPositive()) $fail(__('binance.invalid_rate'));
                }],
        ], messages: [
            'formData.address.required_if' => __('binance.invalid_address'),
            'formData.usd_rate.required_if' => __('binance.invalid_rate'),
            'formData.usd_rate.regex' => __('binance.invalid_rate'),
        ]);
        $settings = app(BinanceSettings::class);
        foreach (['name', 'status', 'coin', 'address', 'usd_rate'] as $key) {
            $settings->{'binance_'.$key} = $this->formData[$key];
        }
        $settings->save();
        return redirect()->route('admin.acquiring.edit', 'binance')->with('binance_notice', __('binance.settings_saved'));
    }

    public function render() { return view('livewire.admin.config.binance'); }
}
