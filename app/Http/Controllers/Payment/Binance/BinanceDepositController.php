<?php

namespace App\Http\Controllers\Payment\Binance;

use App\Enums\Payment\PaymentType;
use App\Http\Controllers\Controller;
use App\Models\BinanceDeposit;
use App\Models\Payment;
use App\Services\Payment\Binance\BinanceDepositService;
use Illuminate\Http\Request;

class BinanceDepositController extends Controller
{
    public function index()
    {
        $payments = auth()->user()->payments()->where('payment_method', 'binance')
            ->whereIn('id', BinanceDeposit::select('payment_id'))->latest()->paginate(15);
        $deposits = BinanceDeposit::whereIn('payment_id', $payments->pluck('id'))->get()->keyBy('payment_id');
        return response()->view('payment.binance.history', compact('payments', 'deposits'))->header('Cache-Control', 'no-store');
    }

    public function show(string $uuid)
    {
        $payment = $this->ownedPayment($uuid);
        $deposit = BinanceDeposit::where('payment_id', $payment->id)->firstOrFail();
        return response()->view('payment.binance.show', compact('payment', 'deposit'))->header('Cache-Control', 'no-store');
    }

    public function submit(Request $request, string $uuid, BinanceDepositService $service)
    {
        $payment = $this->ownedPayment($uuid);
        $validated = $request->validate(['transaction_hash' => ['required', 'regex:/^0x[0-9a-fA-F]{64}$/D']]);
        $service->submit(BinanceDeposit::where('payment_id', $payment->id)->firstOrFail(), $validated['transaction_hash']);
        return redirect()->route('binance.deposits.show', $uuid)->with('binance_notice', __('binance.submitted'));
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
