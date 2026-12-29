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
            'formData.address' => ['nullable', 'regex:/^0x[0-9a-fA-F]{40}$/D'],
            'formData.usd_rate' => ['nullable', 'regex:/^(?:0|[1-9]\d{0,8})(?:\.\d{1,8})?$/D'],
        ]);
        if ($this->formData['status'] && ! BinanceDepositService::configured($this->formData)) {
            $this->addError('formData.address', __('binance.not_configured'));
            return;
        }
        $settings = app(BinanceSettings::class);
        foreach (['name', 'status', 'coin', 'address', 'usd_rate'] as $key) {
            $settings->{'binance_'.$key} = $this->formData[$key];
        }
        $settings->save();
        return redirect()->route('admin.acquiring.edit', 'binance')->with('binance_notice', __('binance.settings_saved'));
    }

    public function render() { return view('livewire.admin.config.binance'); }
}
