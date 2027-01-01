<?php

namespace App\Http\Controllers\Admin\Creator;

use App\Events\User\Creator\CreatorDashboardUpdatedEvent;
use App\Http\Controllers\Controller;
use App\Models\CreatorMonetizationApplication;
use App\Models\CreatorPayoutAccount;
use App\Settings\CreatorMonetizationSettings;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use App\Services\Wallet\WalletPostingService;
use App\Enums\Wallet\TransactionDirection;
use App\Enums\Wallet\TransactionType;

class CreatorMonetizationController extends Controller
{
    public function index()
    {
        $settings = app(CreatorMonetizationSettings::class);
        $currentPeriod = DB::table('creator_monetization_periods')
            ->where('period_start', now()->startOfMonth()->toDateString())
            ->where('currency', strtoupper($settings->currency))->first();
        return view('apps.mpa.admin.creator-monetization.index', [
            'settings' => $settings,
            'currentPeriod' => $currentPeriod,
        ]);
    }

    public function history(Request $request)
    {
        $sections = [
            'applications' => ['pending', 'approved', 'rejected', 'suspended'],
            'payouts' => ['pending', 'verified', 'rejected'],
            'appeals' => ['pending', 'accepted', 'rejected'],
            'traffic' => ['open', 'reviewed', 'confirmed', 'cleared'],
            'adjustments' => [],
        ];
        $section = (string) $request->query('section', 'applications');
        abort_unless(array_key_exists($section, $sections), 404);
        $status = (string) $request->query('status', 'all');
        abort_unless($status === 'all' || in_array($status, $sections[$section], true), 422);
        $search = trim((string) $request->query('search', ''));
        $query = match ($section) {
            'applications' => CreatorMonetizationApplication::query()->with('user')->latest('applied_at')->latest('id'),
            'payouts' => CreatorPayoutAccount::query()->with('user')->latest('submitted_at')->latest('id'),
            default => DB::table(match ($section) {
                'appeals' => 'creator_earning_appeals',
                'traffic' => 'creator_traffic_flags',
                'adjustments' => 'creator_earning_adjustments',
            })->orderByDesc('created_at')->orderByDesc('id'),
        };
        if ($status !== 'all') {
            $query->where('status', $status);
        }
        if ($search !== '') {
            $users = \App\Models\User::query()->select('id')->where(function ($users) use ($search) {
                $users->where('username', 'like', "%{$search}%")
                    ->orWhere('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%");
                if (ctype_digit($search)) {
                    $users->orWhere('id', $search);
                }
            });
            $query->whereIn($section === 'applications' ? 'user_id' : 'creator_id', $users);
        }
        $records = $query->paginate(25)->withQueryString();
        $creatorIds = in_array($section, ['appeals', 'traffic', 'adjustments'], true)
            ? $records->pluck('creator_id') : collect();

        return view('apps.mpa.admin.creator-monetization.history', [
            'section' => $section,
            'statuses' => $sections[$section],
            'status' => $status,
            'search' => $search,
            'records' => $records,
            'creators' => \App\Models\User::query()->whereIn('id', $creatorIds)->get()->keyBy('id'),
        ]);
    }

    public function updateSettings(Request $request)
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'minimum_followers' => ['required', 'integer', 'min:1', 'max:100000000'],
            'monthly_budget' => ['required', 'numeric', 'min:0', 'max:100000000'],
            'currency' => ['required', 'string', 'regex:/^[A-Za-z]{3,8}$/'],
        ]);

        $settings = app(CreatorMonetizationSettings::class);
        if (strcasecmp($settings->currency, $data['currency']) !== 0
            && DB::table('creator_monetization_periods')->where('period_start', now()->startOfMonth()->toDateString())->exists()) {
            throw ValidationException::withMessages([
                'currency' => 'The budget currency cannot change after this month has recorded a qualified view.',
            ]);
        }
        $settings->enabled = (bool) $data['enabled'];
        $settings->minimum_followers = (int) $data['minimum_followers'];
        $settings->monthly_budget_cents = (int) round((float) $data['monthly_budget'] * 100);
        $settings->currency = strtoupper($data['currency']);
        $settings->save();

        return redirect()->route('admin.creator-monetization.index')->with('status', 'Creator monetization settings saved.');
    }

    public function review(Request $request, CreatorMonetizationApplication $application)
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['approved', 'rejected', 'suspended'])],
            'review_reason' => [Rule::requiredIf($request->input('status') === 'rejected'), 'nullable', 'string', 'max:2000'],
        ]);

        $application->update([
            'status' => $data['status'],
            'review_reason' => $data['review_reason'] ?? null,
            'approved_at' => $data['status'] === 'approved' ? ($application->approved_at ?: now()) : null,
        ]);
        CreatorDashboardUpdatedEvent::dispatchSafely((int) $application->user_id);

        return back()->with('status', 'Application review saved.');
    }

    public function reviewPayoutAccount(Request $request, CreatorPayoutAccount $payoutAccount)
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['verified', 'rejected'])],
            'review_reason' => [Rule::requiredIf($request->input('status') === 'rejected'), 'nullable', 'string', 'max:2000'],
        ]);

        abort_unless($payoutAccount->status === 'pending', 409);
        $payoutAccount->update([
            'status' => $data['status'],
            'review_reason' => $data['review_reason'] ?? null,
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
            'verified_at' => $data['status'] === 'verified' ? now() : null,
        ]);
        CreatorDashboardUpdatedEvent::dispatchSafely((int) $payoutAccount->creator_id);

        return back()->with('status', 'Payout account review saved.');
    }

    public function reviewAppeal(Request $request, int $appealId)
    {
        $data = $request->validate(['status' => ['required', Rule::in(['accepted', 'rejected'])], 'admin_note' => ['required', 'string', 'max:4000']]);
        $appeal = DB::table('creator_earning_appeals')->where('id', $appealId)->where('status', 'pending')->first();
        abort_unless($appeal, 409, 'This appeal has already been reviewed.');
        $updated = DB::table('creator_earning_appeals')->where('id', $appealId)->where('status', 'pending')->update([
            'status' => $data['status'], 'admin_note' => $data['admin_note'], 'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(), 'updated_at' => now(),
        ]);
        abort_unless($updated === 1, 409, 'This appeal has already been reviewed.');
        CreatorDashboardUpdatedEvent::dispatchSafely((int) $appeal->creator_id);
        return back()->with('status', 'Creator appeal reviewed.');
    }

    public function reviewTraffic(Request $request, int $flagId)
    {
        $data = $request->validate(['status' => ['required', Rule::in(['reviewed', 'confirmed', 'cleared'])], 'reviewer_note' => ['nullable', 'string', 'max:2000']]);
        DB::table('creator_traffic_flags')->where('id', $flagId)->update([
            'status' => $data['status'], 'reviewer_note' => $data['reviewer_note'] ?? null,
            'reviewed_by' => $request->user()->id, 'reviewed_at' => now(), 'updated_at' => now(),
        ]);
        return back()->with('status', 'Traffic flag reviewed.');
    }

    public function adjustEarnings(Request $request)
    {
        $data = $request->validate([
            'creator_id' => ['required', 'integer', 'exists:users,id'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'between:-100000000,100000000', 'not_in:0'],
            'reason' => ['required', 'string', 'min:10', 'max:4000'],
            'idempotency_key' => ['required', 'string', 'max:140'],
        ]);
        $creator = \App\Models\User::findOrFail($data['creator_id']);
        $amountCents = (int) round((float) $data['amount'] * 100);
        $direction = $amountCents > 0 ? TransactionDirection::INCOMING : TransactionDirection::OUTGOING;
        $amountCents = abs($amountCents);
        $pending = DB::transaction(function () use ($creator, $amountCents, $direction, $data, $request): bool {
            $wallet = \App\Models\Wallet::query()->where('user_id', $creator->id)->lockForUpdate()->firstOrFail();
            $signedAmount = $direction->isIncoming() ? $amountCents : -$amountCents;
            $existing = DB::table('creator_earning_adjustments')->where('idempotency_key', $data['idempotency_key'])->first();
            if ($existing && ((int) $existing->creator_id !== (int) $creator->id
                || (int) $existing->amount_cents !== $signedAmount || $existing->reason !== $data['reason']
                || $existing->currency !== $wallet->currency)) {
                throw ValidationException::withMessages(['idempotency_key' => 'This adjustment key was already used with different details.']);
            }
            $metadata = ['source' => ['name' => 'Creator Earnings Adjustment'], 'reason' => $data['reason'], 'admin_id' => $request->user()->id];
            $key = 'creator-adjustment:'.$data['idempotency_key'];
            $adjustment = [
                'creator_id' => $creator->id, 'amount_cents' => $signedAmount,
                'currency' => $wallet->currency, 'reason' => $data['reason'], 'created_by' => $request->user()->id,
                'idempotency_key' => $data['idempotency_key'],
            ];
            if (!$existing && $direction->isOutgoing() && \App\Services\Wallet\LinkedWalletDebits::stage(
                $wallet, $amountCents, $key, 'creator', compact('metadata', 'adjustment')
            )) return true;

            app(WalletPostingService::class)->postLocked($wallet, $amountCents, $direction,
                TransactionType::ADJUSTMENT, $metadata, $key, $wallet->currency);
            DB::table('creator_earning_adjustments')->insertOrIgnore($adjustment + ['created_at' => now(), 'updated_at' => now()]);

            return false;
        }, 3);
        CreatorDashboardUpdatedEvent::dispatchSafely((int) $creator->id);
        return back()->with('status', $pending ? __('virtual_cards.debit_pending') : 'Creator earnings adjustment posted.');
    }
}
