<?php

namespace App\Http\Controllers\Admin\Acquiring;

use App\Models\User;
use App\Models\VirtualCard;
use App\Models\VirtualCardProfile;
use App\Services\Issuing\Airwallex;
use App\Services\Issuing\AirwallexUnavailable;
use App\Services\Issuing\CompanyCards;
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
        return response()->view('admin::config.acquiring.virtual-cards', [
            'config' => collect($profile)->except(['api_key', 'client_id', 'webhook_secret', 'remote_secret'])->all(),
            'saved' => collect($profile)->map(fn ($value) => filled($value))->all(),
            'mode' => $mode,
            'activeMode' => $settings->airwallex_mode,
            'modes' => VirtualCardSettings::MODES,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function ordering(Request $request, VirtualCardSettings $settings)
    {
        $this->guard($request);
        $mode = $request->query('mode', $settings->airwallex_mode);
        abort_unless(in_array($mode, VirtualCardSettings::MODES, true), 404);
        $profile = $settings->profile($mode);

        $state = $settings->orderingState($mode);
        $company = app(CompanyCards::class);
        if ($profile['funding'] !== 'linked') {
            $state['has_members'] = $company->hasMembers($mode);
        }
        $state['viewer_eligible'] = $company->eligible($request->user(), $mode);
        if ($request->expectsJson()) {
            return response()->json(['data' => $state])->header('Cache-Control', 'private, no-store');
        }

        $request->validate(['member' => ['sometimes', 'integer', 'min:1']]);
        $member = $request->filled('member') ? User::find($request->integer('member')) : null;

        return response()->view('admin::config.acquiring.virtual-card-ordering', ['state' => $state,
            'member' => $member,
            'approved' => $member && $company->approved($member, $mode),
            'memberIssue' => $member ? $company->membershipIssue($member, $mode) : null,
            'config' => collect($profile)->except(['api_key', 'client_id', 'webhook_secret', 'remote_secret'])->all(),
            'saved' => collect($profile)->map(fn ($value) => filled($value))->all(),
            'mode' => $mode,
            'activeMode' => $settings->airwallex_mode,
            'modes' => VirtualCardSettings::MODES,
            'webhookUrl' => route(VirtualCardSettings::callbackRoute('webhook', $mode)),
            'remoteUrl' => route(VirtualCardSettings::callbackRoute('remote-authorization', $mode)),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function membership(Request $request, VirtualCardSettings $settings, CompanyCards $company): RedirectResponse
    {
        $this->guard($request);
        $data = $request->validate([
            'mode' => ['required', 'in:live,test'],
            'user_id' => ['required', 'integer', 'min:1'],
            'decision' => ['required', 'in:approve,revoke,restore'],
            'confirmed' => ['accepted_if:decision,approve', 'accepted_if:decision,restore'],
            'account' => ['required', 'string'],
        ]);
        $mode = $data['mode'];
        $member = User::findOrFail($data['user_id']);
        abort_unless($settings->companyReady($mode) && $settings->profile($mode)['account_id'] === $data['account'], 409);
        $linked = $settings->profile($mode)['funding'] === 'linked';
        if ($data['decision'] === 'restore') {
            // Remove only the restriction, without granting membership in another funding mode.
            abort_unless($linked && $company->membershipIssue($member, $mode) === 'access_restricted', 409);
            $company->memberships($mode)->where('user_id', $member->id)->where('approved', false)->delete();
        } else {
            $approve = $data['decision'] === 'approve';
            if ($approve) {
                abort_unless(!$linked && in_array($company->membershipIssue($member, $mode), [null, 'approval_required'], true), 409);
            }
            $company->setMembership($mode, $member->id, $approve);
        }
        logger()->info('Company card membership updated', [
            'admin_id' => $request->user()->id, 'user_id' => $member->id, 'mode' => $mode, 'decision' => $data['decision'],
        ]);

        return redirect()->route('admin.acquiring.virtual-cards.ordering', ['mode' => $mode, 'member' => $member->id])
            ->withFragment('card-members')->with('virtual_card_member_saved', __('virtual_cards.member_saved'));
    }

    public function cards(Request $request)
    {
        $this->guard($request);
        $mode = $this->listMode($request);
        $query = VirtualCard::query()->when($mode !== 'all', fn ($query) => $query->where('provider_mode', $mode));
        $totals = (clone $query)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $cards = $query->latest()->paginate(25)->withQueryString();
        $transactionCounts = DB::table('virtual_card_transactions')
            ->whereIn('card_id', $cards->getCollection()->pluck('id'))
            ->selectRaw('card_id, count(*) as total')->groupBy('card_id')->pluck('total', 'card_id');
        $userCardCounts = DB::table('virtual_cards')
            ->whereIn('user_id', $cards->getCollection()->pluck('user_id'))
            ->when($mode !== 'all', fn ($query) => $query->where('provider_mode', $mode))
            ->selectRaw('user_id, count(*) as total')->groupBy('user_id')->pluck('total', 'user_id');

        return response()->view('admin::config.acquiring.virtual-card-list', compact('mode', 'cards', 'totals', 'transactionCounts', 'userCardCounts'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function card(Request $request, VirtualCard $card)
    {
        $this->guard($request);
        $mode = $card->provider_mode;
        $holderStatus = VirtualCardProfile::where('user_id', $card->user_id)
            ->where('provider_mode', $mode)->where('issuer_account', $card->issuer_account ?? '')->value('status');
        $audit = DB::table('virtual_card_audit')->where('card_id', $card->id)->latest('id')->limit(25)->get();
        $feePosting = DB::table('wallet_transactions')->where('wallet_id', $card->wallet_id)
            ->where('idempotency_key', 'virtual-card:fee:'.$card->id)->value('id');
        $transactions = DB::table('virtual_card_transactions as t')
            ->leftJoin('virtual_card_reservations as r', function ($join) {
                $join->on('r.card_id', '=', 't.card_id')->on('r.reference', '=', DB::raw("CONCAT('spend:', t.id)"));
            })
            ->where('t.card_id', $card->id)->select('t.*', 'r.held_cents')
            ->latest('t.occurred_at')->paginate(25)->withQueryString();
        $transactionIds = DB::table('virtual_card_transactions')->where('card_id', $card->id)
            ->selectRaw($mode === 'live' ? 'SUBSTR(id, 6)' : 'id');
        $receipts = DB::table('virtual_card_receipts')
            ->where(function ($query) use ($card, $transactionIds) {
                $query->where(function ($query) use ($card) {
                    $query->where('kind', 'card')->where('resource_id', $card->provider_id ?? '');
                })->orWhere(function ($query) use ($transactionIds) {
                    $query->where('kind', 'transaction')->whereIn('resource_id', $transactionIds);
                });
            })
            ->when($mode === 'live', fn ($query) => $query->where('id', 'like', 'live:%'))
            ->when($mode === 'test', fn ($query) => $query->where('id', 'not like', 'live:%'))
            ->latest()->paginate(25, ['*'], 'receipts_page')->withQueryString();

        $moves = DB::table('virtual_card_moves')->where('wallet_id', $card->wallet_id)
            ->where(fn ($q) => $q->where('from_card', $card->id)->orWhere('to_card', $card->id))
            ->latest('created_at')->limit(25)->get();
        $budget = app(\App\Services\Issuing\CardBudgets::class)->balance($card);
        $linkedDebits = $card->funded_limit_cents === 0
            ? DB::table('linked_wallet_debits')->where('card_id', $card->id)->where('wallet_id', $card->wallet_id)
                ->latest('created_at')->limit(25)->get(['operation', 'amount_cents', 'status', 'confirmed_cents', 'created_at'])
            : collect();
        return response()->view('admin::config.acquiring.virtual-card-detail',
            compact('mode', 'card', 'feePosting', 'holderStatus', 'transactions', 'receipts', 'audit', 'moves', 'budget', 'linkedDebits'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function exceptions(Request $request)
    {
        $this->guard($request);
        $mode = $this->listMode($request);
        $entries = DB::table('virtual_card_transactions')->whereNotNull('issue')
            ->when($mode !== 'all', fn ($query) => $query->whereIn('card_id',
                VirtualCard::query()->select('id')->where('provider_mode', $mode)))
            ->latest('updated_at')->paginate(25)->withQueryString();

        return response()->view('admin::config.acquiring.virtual-card-exceptions', compact('mode', 'entries'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function webhooks(Request $request)
    {
        $this->guard($request);
        $mode = $this->listMode($request);
        $receipts = DB::table('virtual_card_receipts')->whereIn('kind', ['transaction', 'card'])
            ->when($mode === 'live', fn ($query) => $query->where('id', 'like', 'live:%'))
            ->when($mode === 'test', fn ($query) => $query->where('id', 'not like', 'live:%'))
            ->latest()->paginate(25)->withQueryString();

        return response()->view('admin::config.acquiring.virtual-card-webhooks', compact('mode', 'receipts'))
            ->header('Cache-Control', 'private, no-store');
    }

    private function listMode(Request $request): string
    {
        $mode = $request->query('mode', 'all');
        abort_unless(in_array($mode, ['all', ...VirtualCardSettings::MODES], true), 404);

        return $mode;
    }

    public function update(Request $request, VirtualCardSettings $settings)
    {
        $this->guard($request);
        $mode = $request->input('mode');
        abort_unless(in_array($mode, VirtualCardSettings::MODES, true), 422);
        $back = redirect()->route($request->input('return_to') === 'ordering'
            ? 'admin.acquiring.virtual-cards.ordering' : 'admin.acquiring.virtual-cards.show', ['mode' => $mode]);
        $validator = Validator::make($request->all(), [
            'action' => ['required', 'in:save,check,activate'],
            'return_to' => ['sometimes', 'in:settings,ordering'],
            'enabled' => ['sometimes', 'boolean'],
            'funding' => ['sometimes', 'required', 'in:remote,reserved,linked'],
            'fee' => ['sometimes', 'required', 'numeric', 'decimal:0,2', 'min:0', 'max:10000'],
            'replacement_fee' => ['sometimes', 'required', 'numeric', 'decimal:0,2', 'min:0', 'max:10000'],
            'limit' => ['sometimes', 'required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:5000'],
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
        foreach (['program', 'login_as', 'created_by', 'limit_currency', 'funding'] as $field) {
            if (array_key_exists($field, $data)) {
                $candidate[$field] = $data[$field] ?? '';
            }
        }
        foreach (['fee' => 'company_fee_cents', 'replacement_fee' => 'replacement_fee_cents', 'limit' => 'company_limit_cents'] as $input => $field) {
            if (isset($data[$input])) {
                $candidate[$field] = (int) round($data[$input] * 100);
            }
        }
        $candidate['max_cards'] = VirtualCard::MAX_OPEN_PER_USER;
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

        $issuerLimits = in_array($candidate['funding'], ['reserved', 'linked'], true);
        if ($candidate['funding'] !== $previous['funding'] && !$check &&
            VirtualCard::where('provider_mode', $mode)->whereNotIn('status', VirtualCard::TERMINAL)->exists()) {
            return $back->withErrors(['funding' => __('virtual_cards.funding_locked')]);
        }
        if ($candidate['enabled'] && ! $check) {
            $missing = [];
            if ($issuerLimits && !$proposed->fundingAllowed($mode)) {
                $missing['funding'] = __($candidate['funding'] === 'linked'
                    ? 'virtual_cards.linked_policy_disabled' : 'virtual_cards.remote_required');
            }
            if (! filled($candidate['client_id']) || ! filled($candidate['api_key'])) {
                $missing['client_id'] = __('virtual_cards.missing_credentials');
            }
            if ($candidate['funding'] !== 'linked' && !app(CompanyCards::class)->hasMembers($mode)) {
                $missing['members'] = __('virtual_cards.members_missing');
            }
            foreach ($candidate['funding'] === 'remote' ? ['program', 'webhook_secret', 'remote_secret'] : ['program', 'webhook_secret'] as $field) {
                if (! filled($candidate[$field])) {
                    $missing[$field] = __('virtual_cards.missing_'.$field);
                }
            }
            if (! $proposed->companyReady($mode)) {
                $missing['company'] = __('virtual_cards.company_missing');
            }
            if ($missing !== []) {
                return $back->withErrors($missing);
            }
        }

        // Basic settings may be saved before Issuing or Remote Authorization has been provisioned.
        if ($check || $candidate['enabled'] || $data['action'] === 'activate') {
            try {
                if ($check) {
                    $report = $airwallex->checkAccess($mode, $candidate['funding']);
                    $back->with('virtual_cards_access', ['mode' => $mode, 'funding' => $candidate['funding'], ...$report]);
                    $issues = $report['issues'];
                    foreach ($report['access'] as $path => $status) {
                        if ($path !== 'balances/current' && $status !== 'verified') {
                            if ($candidate === $previous) {
                                Cache::put($settings->probeKey($mode), 'unreachable', 180);
                            }
                            return $back->withErrors(['connection' => __('virtual_cards.access_'.$status)]);
                        }
                    }
                } else {
                    $issues = $airwallex->fundingIssues($mode, $candidate['funding']);
                }
                if (!$check && $candidate['enabled'] && $issuerLimits && $issues === []) {
                    $airwallex->request('GET', 'cards', ['page_size' => 10], $mode);
                    $airwallex->request('GET', 'cardholders', ['page_size' => 10], $mode);
                    $airwallex->request('GET', 'card_transactions', ['page_size' => 10], $mode);
                }
                if ($check && $candidate === $previous) {
                    Cache::put($settings->probeKey($mode), $issues[0] ?? 'ready', 180);
                }
                if ($check && $candidate['funding'] === 'reserved') {
                    if (!config("issuing.$mode.allow_reserved_orders")) {
                        return $back->with('virtual_cards_saved', __('virtual_cards.connection_verified'))
                            ->withErrors(['funding' => __('virtual_cards.remote_required')]);
                    }

                    return $back->with('virtual_cards_saved', __($issues === [] ? 'virtual_cards.reserved_ready' : 'virtual_cards.reserved_not_ready'));
                }
                if ($check && $issues === []) {
                    $back->with('virtual_cards_saved', __($candidate['funding'] === 'remote'
                        ? 'virtual_cards.connection_ready' : 'virtual_cards.issuer_limits_verified'));
                    if ($candidate['funding'] === 'linked' && !$proposed->fundingAllowed($mode)) {
                        $back->with('virtual_cards_setup_hint', __('virtual_cards.linked_policy_disabled'));
                    }
                    if ($candidate['funding'] === 'remote' && !filled($candidate['remote_secret'])) {
                        $back->with('virtual_cards_setup_hint', __('virtual_cards.missing_remote_secret'));
                    }

                    return $back;
                }
                if ($issues !== [] && ($check || $candidate['enabled'])) {
                    if ($check) {
                        $back->with('virtual_cards_saved', __('virtual_cards.connection_verified'));
                    }

                    return $back->withErrors(['enabled' => array_map(fn ($issue) => __('virtual_cards.'.$issue), $issues)]);
                }
            } catch (AirwallexUnavailable $error) {
                if ($check && $candidate === $previous) {
                    Cache::put($settings->probeKey($mode), 'unreachable', 180);
                }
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
        if ($candidate['enabled']) {
            Cache::put($settings->probeKey($mode), 'ready', 180);
        }

        return $back->with('virtual_cards_saved', __('virtual_cards.saved'));
    }

    private function guard(Request $request): void
    {
        abort_unless(VirtualCardSettings::available(), 404);
        abort_unless($request->user()?->isAdmin() || $request->user()?->isRoot(), 403);
    }
}
