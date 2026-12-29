<?php

namespace App\Http\Controllers\Admin\Acquiring;

use App\Models\VirtualCard;
use App\Services\Issuing\Airwallex;
use App\Services\Issuing\AirwallexUnavailable;
use App\Settings\VirtualCardSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class VirtualCardsController
{
    public function show(Request $request, VirtualCardSettings $settings)
    {
        $this->guard($request);
        $cards = VirtualCard::query()->latest()->paginate(25, ['*'], 'cards_page');
        $exceptions = DB::table('virtual_card_transactions')->whereNotNull('issue')->latest('updated_at')->limit(20)->get();
        $receipts = DB::table('virtual_card_receipts')->whereIn('kind', ['transaction', 'card'])->latest()->limit(20)->get();

        return response()->view('admin::config.acquiring.virtual-cards', [
            'config' => collect($settings->airwallex)->except(['api_key', 'client_id', 'webhook_secret', 'remote_secret'])->all(),
            'saved' => collect($settings->airwallex)->map(fn ($value) => filled($value))->all(),
            'cards' => $cards,
            'exceptions' => $exceptions,
            'receipts' => $receipts,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, VirtualCardSettings $settings, Airwallex $airwallex)
    {
        $this->guard($request);
        $back = redirect()->route('admin.acquiring.virtual-cards.show');
        $validator = Validator::make($request->all(), [
            'enabled' => ['sometimes', 'boolean'],
            'fee' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:10000'],
            'replacement_fee' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:10000'],
            'limit' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:100000'],
            'max_cards' => ['required', 'integer', 'min:1', 'max:25'],
            'program' => ['nullable', 'in:COMMERCIAL,CONSUMER'],
            'account_id' => ['nullable', 'regex:/^acct_[A-Za-z0-9]{1,80}$/D'],
            'on_behalf_of' => ['sometimes', 'boolean'],
            'client_id' => ['nullable', 'string', 'max:256'],
            'api_key' => ['nullable', 'string', 'max:512'],
            'webhook_secret' => ['nullable', 'string', 'max:512'],
            'remote_secret' => ['nullable', 'string', 'max:512'],
        ]);
        if ($validator->fails()) {
            return $back->withErrors($validator);
        }

        $data = $validator->validated();
        $previous = $settings->airwallex;
        $candidate = array_replace($previous, [
            'enabled' => $request->boolean('enabled'),
            'fee_cents' => (int) round($data['fee'] * 100),
            'replacement_fee_cents' => (int) round($data['replacement_fee'] * 100),
            'limit_cents' => (int) round($data['limit'] * 100),
            'max_cards' => (int) $data['max_cards'],
            'program' => $data['program'] ?? '',
            'account_id' => $data['account_id'] ?? '',
            'on_behalf_of' => $request->boolean('on_behalf_of'),
        ]);
        foreach (['client_id', 'api_key', 'webhook_secret', 'remote_secret'] as $name) {
            if (filled($data[$name] ?? null)) {
                $candidate[$name] = $data[$name];
            }
        }
        if (($candidate['account_id'] !== $previous['account_id'] || $candidate['on_behalf_of'] !== $previous['on_behalf_of'])
            && VirtualCard::exists()) {
            return $back->withErrors(['account_id' => __('virtual_cards.account_locked')]);
        }

        $settings->airwallex = $candidate;
        if ($candidate['enabled']) {
            try {
                $ready = $settings->ordering() && $airwallex->remoteAuthorizationReady();
            } catch (AirwallexUnavailable) {
                $ready = false;
            }
            if (! $ready) {
                $settings->airwallex = $previous;

                return $back->withErrors(['enabled' => __('virtual_cards.configure_remote')]);
            }
        }
        $settings->save();

        return $back->with('virtual_cards_saved', __('virtual_cards.saved'));
    }

    private function guard(Request $request): void
    {
        abort_unless(VirtualCardSettings::available(), 404);
        abort_unless($request->user()?->isAdmin() || $request->user()?->isRoot(), 403);
    }
}
