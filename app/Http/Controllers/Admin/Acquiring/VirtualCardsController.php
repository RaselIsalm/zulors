<?php

namespace App\Http\Controllers\Admin\Acquiring;

use App\Models\VirtualCard;
use App\Models\VirtualCardProfile;
use App\Services\Issuing\Airwallex;
use App\Services\Issuing\AirwallexUnavailable;
use App\Settings\VirtualCardSettings;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class VirtualCardsController
{
    public function show(Request $request, VirtualCardSettings $settings)
    {
        $this->guard($request);
        $mode = $request->query('mode', $settings->airwallex_mode);
        abort_unless(in_array($mode, VirtualCardSettings::MODES, true), 404);
        $profile = $settings->profile($mode);
        $cards = VirtualCard::query()->latest()->paginate(25, ['*'], 'cards_page');
        $exceptions = DB::table('virtual_card_transactions')->whereNotNull('issue')->latest('updated_at')->limit(20)->get();
        $receipts = DB::table('virtual_card_receipts')->whereIn('kind', ['transaction', 'card'])->latest()->limit(20)->get();

        return response()->view('admin::config.acquiring.virtual-cards', [
            'config' => collect($profile)->except(['api_key', 'client_id', 'webhook_secret', 'remote_secret'])->all(),
            'saved' => collect($profile)->map(fn ($value) => filled($value))->all(),
            'mode' => $mode,
            'activeMode' => $settings->airwallex_mode,
            'modes' => VirtualCardSettings::MODES,
            'webhookUrl' => route(VirtualCardSettings::callbackRoute('webhook', $mode)),
            'remoteUrl' => route(VirtualCardSettings::callbackRoute('remote-authorization', $mode)),
            'cards' => $cards,
            'exceptions' => $exceptions,
            'receipts' => $receipts,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, VirtualCardSettings $settings)
    {
        $this->guard($request);
        $mode = $request->input('mode');
        abort_unless(in_array($mode, VirtualCardSettings::MODES, true), 422);
        $back = redirect()->route('admin.acquiring.virtual-cards.show', ['mode' => $mode]);
        $validator = Validator::make($request->all(), [
            'action' => ['required', 'in:save,check,activate'],
            'enabled' => ['sometimes', 'boolean'],
            'fee' => ['sometimes', 'required', 'numeric', 'decimal:0,2', 'min:0', 'max:10000'],
            'replacement_fee' => ['sometimes', 'required', 'numeric', 'decimal:0,2', 'min:0', 'max:10000'],
            'limit' => ['sometimes', 'required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:100000'],
            'max_cards' => ['sometimes', 'required', 'integer', 'min:1', 'max:25'],
            'program' => ['sometimes', 'nullable', 'in:COMMERCIAL,CONSUMER'],
            'login_as' => ['sometimes', 'nullable', 'regex:/^acct_[A-Za-z0-9]{1,80}$/D'],
            'client_id' => ['nullable', 'string', 'max:256', 'regex:/^[!-~]+$/D'],
            'api_key' => ['nullable', 'string', 'max:512', 'regex:/^(?!acct_)[!-~]+$/iD'],
            'webhook_secret' => ['nullable', 'string', 'max:512'],
            'remote_secret' => ['nullable', 'string', 'max:512'],
            'created_by' => ['sometimes', 'nullable', 'string', 'max:160'],
            'limit_currency' => ['sometimes', 'required', 'in:USD'],
        ], ['api_key.regex' => __('virtual_cards.api_key_help')]);
        if ($validator->fails()) {
            return $back->withErrors($validator);
        }

        $data = $validator->validated();
        $lock = Cache::lock('airwallex-admin-settings', 75);
        if (! $lock->get()) {
            return $back->withErrors(['connection' => __('virtual_cards.settings_busy')]);
        }

        try {
            return $this->saveProfile($settings->refresh(), $mode, $data, $back);
        } finally {
            $lock->release();
        }
    }

    private function saveProfile(VirtualCardSettings $settings, string $mode, array $data, RedirectResponse $back): RedirectResponse
    {
        $previous = $settings->profile($mode);
        $candidate = $previous;
        foreach (['client_id', 'api_key', 'webhook_secret', 'remote_secret'] as $field) {
            if (filled($data[$field] ?? null)) {
                $candidate[$field] = $data[$field];
            }
        }
        foreach (['program', 'login_as', 'created_by', 'limit_currency'] as $field) {
            if (array_key_exists($field, $data)) {
                $candidate[$field] = $data[$field] ?? '';
            }
        }
        foreach (['fee' => 'fee_cents', 'replacement_fee' => 'replacement_fee_cents', 'limit' => 'limit_cents'] as $input => $field) {
            if (isset($data[$input])) {
                $candidate[$field] = (int) round($data[$input] * 100);
            }
        }
        if (isset($data['max_cards'])) {
            $candidate['max_cards'] = (int) $data['max_cards'];
        }
        if (isset($data['enabled'])) {
            $candidate['enabled'] = (bool) $data['enabled'];
        }
        if (filled($candidate['login_as'])) {
            $candidate['account_id'] = $candidate['login_as'];
            $candidate['on_behalf_of'] = false;
        } elseif (filled($previous['login_as'])) {
            $candidate['account_id'] = '';
        }

        $other = $settings->profile($mode === 'live' ? 'test' : 'live');
        foreach (['webhook_secret', 'remote_secret'] as $field) {
            if (filled($candidate[$field]) && hash_equals($other[$field], $candidate[$field])) {
                return $back->withErrors([$field => __('virtual_cards.distinct_secrets')]);
            }
        }

        $proposed = clone $settings;
        $proposed->setProfile($mode, $candidate);
        $airwallex = new Airwallex($proposed);
        $check = $data['action'] === 'check';
        if (! $check && ($candidate['login_as'] !== $previous['login_as'] || $candidate['client_id'] !== $previous['client_id'])
            && (VirtualCard::where('provider_mode', $mode)->exists()
                || VirtualCardProfile::where('provider_mode', $mode)->exists())) {
            return $back->withErrors(['login_as' => __('virtual_cards.account_locked')]);
        }

        // Basic settings may be saved before Issuing or Remote Authorization has been provisioned.
        if ($check || $candidate['enabled'] || $data['action'] === 'activate') {
            try {
                $remoteReady = $airwallex->remoteAuthorizationReady($mode);
                if ($check) {
                    $airwallex->request('GET', 'cards', ['page_size' => 10], $mode);
                    $airwallex->request('GET', 'cardholders', ['page_size' => 10], $mode);
                    $airwallex->request('GET', 'card_transactions', ['page_size' => 10], $mode);

                    return $back->with('virtual_cards_saved', __($remoteReady
                        ? 'virtual_cards.connection_ready' : 'virtual_cards.connection_remote_needed'));
                }
                if ($candidate['enabled'] && (! $remoteReady || ! $proposed->ordering($mode))) {
                    return $back->withErrors(['enabled' => __('virtual_cards.configure_remote')]);
                }
            } catch (AirwallexUnavailable $error) {
                return $back->withErrors(['connection' => __(match ($error->status) {
                    401 => 'virtual_cards.connection_credentials',
                    403 => 'virtual_cards.connection_scope',
                    default => 'virtual_cards.provider_unavailable',
                })]);
            }
        }
        $settings->setProfile($mode, $candidate);
        if ($data['action'] === 'activate') {
            $settings->airwallex_mode = $mode;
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
