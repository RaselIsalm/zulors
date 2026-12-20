<?php

namespace App\Http\Controllers\Admin\Creator;

use App\Http\Controllers\Controller;
use App\Models\CreatorMonetizationApplication;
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
        return view('apps.mpa.admin.creator-monetization.index', [
            'settings' => app(CreatorMonetizationSettings::class),
            'applications' => CreatorMonetizationApplication::query()->with('user')->latest('applied_at')->paginate(25),
            'appeals' => DB::table('creator_earning_appeals')->where('status', 'pending')->latest()->limit(25)->get(),
            'trafficFlags' => DB::table('creator_traffic_flags')->where('status', 'open')->latest()->limit(25)->get(),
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

        return redirect()->route('admin.creator-monetization.index')->with('status', 'Application review saved.');
    }

    public function reviewAppeal(Request $request, int $appealId)
    {
        $data = $request->validate(['status' => ['required', Rule::in(['accepted', 'rejected'])], 'admin_note' => ['required', 'string', 'max:4000']]);
        DB::table('creator_earning_appeals')->where('id', $appealId)->where('status', 'pending')->update([
            'status' => $data['status'], 'admin_note' => $data['admin_note'], 'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(), 'updated_at' => now(),
        ]);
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
            'amount' => ['required', 'numeric', 'not_in:0'],
            'reason' => ['required', 'string', 'min:10', 'max:4000'],
            'idempotency_key' => ['required', 'string', 'max:160'],
        ]);
        $creator = \App\Models\User::findOrFail($data['creator_id']);
        $amountCents = (int) round((float) $data['amount'] * 100);
        $direction = $amountCents > 0 ? TransactionDirection::INCOMING : TransactionDirection::OUTGOING;
        $amountCents = abs($amountCents);
        app(WalletPostingService::class)->post($creator, $amountCents, $direction, TransactionType::ADJUSTMENT,
            ['source' => ['name' => 'Creator Earnings Adjustment'], 'reason' => $data['reason'], 'admin_id' => $request->user()->id],
            'creator-adjustment:'.$data['idempotency_key'], $creator->wallet->currency);
        DB::table('creator_earning_adjustments')->insertOrIgnore([
            'creator_id' => $creator->id, 'amount_cents' => $direction->isIncoming() ? $amountCents : -$amountCents,
            'currency' => $creator->wallet->currency, 'reason' => $data['reason'], 'created_by' => $request->user()->id,
            'idempotency_key' => $data['idempotency_key'], 'created_at' => now(), 'updated_at' => now(),
        ]);
        return back()->with('status', 'Creator earnings adjustment posted.');
    }
}
