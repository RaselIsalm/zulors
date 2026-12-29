<?php

namespace App\Http\Controllers\Payment\Binance;

use App\Enums\Payment\PaymentType;
use App\Http\Controllers\Controller;
use App\Models\BinanceDeposit;
use App\Models\BinanceMailNotice;
use App\Models\Payment;
use App\Services\Payment\Binance\BinanceDepositService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class BinanceDepositController extends Controller
{
    public function index()
    {
        return redirect('/wallet#transactions');
    }

    public function show(string $uuid)
    {
        $payment = $this->ownedPayment($uuid);
        $deposit = BinanceDeposit::where('payment_id', $payment->id)->firstOrFail();
        if ($deposit->mail_checkout && in_array($deposit->state, ['processing', 'credited'], true)) {
            return redirect('/wallet?binance_tracking=1#transactions');
        }
        return response()->view('payment.binance.show', compact('payment', 'deposit'))->header('Cache-Control', 'no-store');
    }

    public function status(string $uuid)
    {
        $payment = $this->ownedPayment($uuid);
        $deposit = BinanceDeposit::where('payment_id', $payment->id)->where('mail_checkout', true)->firstOrFail();

        return response()->json([
            'state' => $deposit->display_state,
            'time' => now()->timestamp,
        ])->header('Cache-Control', 'no-store');
    }

    public function notices()
    {
        abort_unless(config('binance.mail_checkout'), 404);
        $notices = BinanceMailNotice::query()
            ->leftJoin('binance_deposit_receipts as receipt', 'receipt.mail_notice_id', '=', 'binance_mail_notices.id')
            ->select('binance_mail_notices.*', 'receipt.payment_id as verified_payment_id')
            ->latest('binance_mail_notices.detected_at')->orderByDesc('binance_mail_notices.id')->paginate(20);
        $counts = BinanceDeposit::where('coin', 'USDT')->whereIn('state', ['processing', 'under_review', 'credited', 'rejected'])
            ->selectRaw('state, count(*) as total')->groupBy('state')->pluck('total', 'state');

        return view('payment.binance.notices', compact('notices', 'counts'));
    }

    public function candidates(int $noticeId)
    {
        abort_unless(config('binance.mail_checkout'), 404);
        $notice = BinanceMailNotice::findOrFail($noticeId);
        $orders = $notice->candidates()->paginate(25);
        $verifiedPaymentId = DB::table('binance_deposit_receipts')->where('mail_notice_id', $noticeId)->value('payment_id');

        return view('payment.binance.candidates', compact('notice', 'orders', 'verifiedPaymentId'));
    }

    public function verifyInternal(Request $request, int $depositId, BinanceDepositService $service)
    {
        $verified = $request->validate([
            'binance_reference' => ['required', 'string', 'max:64'],
            'verified_amount' => ['required', 'string', 'max:64'],
            'verified_paid_at' => ['required', 'date_format:Y-m-d H:i:s'],
            'review_note' => ['required', 'string', 'min:20', 'max:2000'],
            'verified_receipt_and_owner' => ['required', 'accepted'],
            'notice_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $deposit = BinanceDeposit::findOrFail($depositId);
        $service->verifyInternal(
            $deposit, $request->user(), $verified['binance_reference'], $verified['verified_amount'],
            Carbon::createFromFormat('Y-m-d H:i:s', $verified['verified_paid_at'], 'UTC'),
            $verified['review_note'], isset($verified['notice_id']) ? (int) $verified['notice_id'] : null,
        );

        return redirect()->route('admin.payments.show', $deposit->payment_id)
            ->with('binance_notice', __('binance.internal_verified'));
    }

    public function submit(Request $request, string $uuid, BinanceDepositService $service)
    {
        $payment = $this->ownedPayment($uuid);
        $validated = $request->validate(['transaction_hash' => ['required', 'regex:/^0x[0-9a-fA-F]{64}$/D']]);
        $service->submit(BinanceDeposit::where('payment_id', $payment->id)->firstOrFail(), $validated['transaction_hash']);
        return redirect('/wallet?payment=pending#transactions');
    }

    public function review(Request $request, int $depositId, BinanceDepositService $service)
    {
        $validated = $request->validate([
            'decision' => ['required', 'in:approve,reject'],
            'review_note' => ['required', 'string', 'min:20', 'max:2000'],
            'verified_receipt_and_owner' => ['required_if:decision,approve', 'accepted_if:decision,approve'],
        ]);
        $deposit = BinanceDeposit::findOrFail($depositId);
        $service->review($deposit, auth()->user(), $validated['decision'] === 'approve', $validated['review_note']);
        return redirect()->route('admin.payments.show', $deposit->payment_id)->with('binance_notice', __('binance.review_saved'));
    }

    private function ownedPayment(string $uuid): Payment
    {
        return auth()->user()->payments()->where('payment_method', 'binance')
            ->where('payment_type', PaymentType::DEPOSIT)->where('payment_uuid', $uuid)->firstOrFail();
    }
}
