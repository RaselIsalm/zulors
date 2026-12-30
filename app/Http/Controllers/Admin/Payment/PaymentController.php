<?php

namespace App\Http\Controllers\Admin\Payment;

use App\Models\Payment;
use App\Enums\Payment\PaymentStatus;
use App\Enums\Payment\PaymentType;
use App\Events\Wallet\DepositChanged;
use App\Services\Payment\Drivers\NowPaymentsDriver;
use App\Services\Payment\Handlers\DepositPaymentHandler;
use App\Services\Payment\NowPayments\NowPaymentsCheckout;
use App\Settings\Acquiring\NowPaymentsSettings;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;

class PaymentController extends Controller
{
    public function index(Request $request)
    {
        $query = Payment::with(['user'])->latest();
        if ($request->filled('binance_order')) {
            $validated = $request->validate(['binance_order' => ['required', 'uuid']]);
            $query->where('payment_method', 'binance')->where('payment_uuid', $validated['binance_order']);
        }
        if (NowPaymentsSettings::available() && ($request->filled('np_search') || $request->filled('np_status'))) {
            $request->validate(['np_search' => 'nullable|string|max:192', 'np_status' => 'nullable|string|max:40']);
            $query->where('payment_method','nowpayments');
            $needle = trim((string) $request->input('np_search'));
            if ($needle !== '') {
                $query->where(function ($q) use ($needle) {
                    $q->where('payment_uuid',$needle)->orWhere('reference_id',$needle)
                        ->orWhere('metadata->nowpayments->payment_id',$needle)
                        ->orWhereIn('id', DB::table('nowpayment_attempts')->select('payment_id')
                            ->where('provider_id',$needle)->orWhere('txid',$needle));
                });
            }
            $state = $request->input('np_status');
            if (in_array($state, ['underpaid','overpaid','wrong_asset','multiple_payments'], true)) {
                $query->where(fn ($q) => $q->whereIn('id', DB::table('nowpayment_attempts')->select('payment_id')->where('review_reason',$state))
                    ->orWhere('metadata->nowpayments->review_reason',$state));
            } elseif ($state === 'needs_review') {
                $query->where('metadata->nowpayments->state','needs_review');
            } elseif ($state && $state !== 'all') {
                $query->where('status',$state);
            }
        }
        $payments = $query->paginate(10);

        return view('admin::payments.index.index', [
            'payments' => $payments,
        ]);
    }

    public function show(Request $request, $paymentId)
    {
        $paymentData = Payment::with(['user'])->findOrFail($paymentId);

        $metadata = $paymentData->metadata;
        $history = [];
        if ($paymentData->payment_method === 'nowpayments') {
            $history = [
                'attempts' => DB::table('nowpayment_attempts')->where('payment_id',$paymentId)->orderByDesc('id')->get(),
                'reviews' => DB::table('nowpayment_reviews')->where('payment_id',$paymentId)->orderByDesc('id')->get(),
                'events' => DB::table('payment_webhook_events')->where('provider','nowpayments')->where('object_id',$paymentData->payment_uuid)
                    ->latest('id')->limit(100)->get(['event_type','created_at','status']),
            ];
            $metadata = array_filter([
                'Mode' => data_get($metadata, 'nowpayments.mode', 'sandbox'),
                'Charge (USD)' => data_get($metadata, 'nowpayments.charge_usd'),
                'Total (USD)' => data_get($metadata, 'nowpayments.total_usd'),
                'Credited (USD)' => data_get($metadata, 'nowpayments.credited_usd'),
                'Credited at' => data_get($metadata, 'nowpayments.credited_at'),
                'Review reason' => data_get($metadata, 'nowpayments.review_reason'),
                __('nowpayments.checkout_status') => data_get($metadata, 'nowpayments.state'),
                __('nowpayments.provider_payment_id') => data_get($metadata, 'nowpayments.payment_id'),
                __('nowpayments.last_checked') => data_get($metadata, 'nowpayments.last_reconciled_at', data_get($metadata, 'nowpayments.last_checked_at')),
                __('nowpayments.reconcile_error') => data_get($metadata, 'nowpayments.reconcile_error'),
            ]);
        }

        return view('admin::payments.show.index', [
            'paymentData' => $paymentData,
            'metadata' => $metadata, 'history' => $history,
        ]);
    }

    public function review(Request $request, int $paymentId, NowPaymentsCheckout $checkout, NowPaymentsDriver $driver)
    {
        abort_unless(NowPaymentsSettings::available(), 404);
        $admin = $request->user();
        abort_unless($admin?->isAdmin() || $admin?->isRoot(), 403);
        $payment = Payment::where('payment_method','nowpayments')->where('payment_type',PaymentType::DEPOSIT)->findOrFail($paymentId);
        $input = $request->validate([
            'action' => 'required|in:recheck,note,refund',
            'provider_id' => ['nullable','string','regex:/^[0-9]{1,40}$/D'],
            'reason' => 'required|string|min:4|max:500',
        ]);
        $action = $input['action'];
        $providerId = $input['provider_id'] ?? null;
        if ($action === 'refund') {
            abort_unless($admin->isRoot() && $payment->user_id !== $admin->id, 403);
            $request->validate(['current_password' => 'required|current_password', 'confirm' => 'accepted']);
            $providerId = data_get($payment->metadata, 'nowpayments.credited_id');
            abort_unless($payment->status->isCompleted() && NowPaymentsDriver::validId($providerId), 409);
        }
        $success = $action === 'note' || $checkout->reconcile($payment, $driver, $providerId, $action === 'refund' ? 'refunded' : null);
        $result = DB::transaction(function () use ($payment, $admin, $input, $providerId, $action, $success) {
            $fresh = Payment::lockForUpdate()->findOrFail($payment->id);
            $result = $success ? $action : 'lookup_failed';
            if ($action === 'refund' && $success) {
                $np = $fresh->metadata['nowpayments'];
                $attempt = $np['attempts'][$providerId] ?? [];
                if (!$fresh->status->isCompleted() || ($np['credited_id'] ?? null) !== $providerId
                    || ($attempt['status'] ?? null) !== 'refunded' || ($np['review_reason'] ?? null) !== 'refunded') {
                    $result = 'refund_unverified';
                } else {
                    (new DepositPaymentHandler($fresh))->applyRefund(
                        BigDecimal::of($fresh->amount)->multipliedBy(100)->toInt(),
                        'nowpayments:refund:'.$np['mode'].':'.$providerId, ['currency'=>'USD','admin_id'=>$admin->id]
                    );
                    $fresh->refresh();
                    $meta = $fresh->metadata;
                    $meta['nowpayments']['state'] = 'refunded';
                    $meta['nowpayments']['review_reason'] = null;
                    $fresh->update(['metadata' => $meta]);
                    DB::afterCommit(fn () => DepositChanged::notify($fresh->user_id, $fresh->payment_uuid));
                }
            }
            DB::table('nowpayment_reviews')->insert([
                'payment_id' => $fresh->id, 'admin_id' => $admin->id, 'action' => $result,
                'provider_id' => $providerId, 'reason' => $input['reason'], 'created_at' => now(),
            ]);
            return $result;
        }, 3);

        return back()->with('np_result', match ($result) {
            'lookup_failed' => 'Lookup incomplete. Check the payment ID, authentication and status error.',
            'refund_unverified' => 'The provider did not verify a full refund. No adjustment was made.',
            'refund' => 'Verified refund posted to the ledger.',
            'note' => 'Review note saved.',
            default => 'Provider check completed. See the current status below.',
        });
    }
}
