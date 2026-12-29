<?php

namespace App\Http\Controllers\Admin\Payment;

use App\Models\Payment;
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
        $payments = $query->paginate(10);

        return view('admin::payments.index.index', [
            'payments' => $payments,
        ]);
    }

    public function show(Request $request, $paymentId)
    {
        $paymentData = Payment::with(['user'])->findOrFail($paymentId);

        $metadata = $paymentData->metadata;
        if ($paymentData->payment_method === 'nowpayments') {
            $metadata = array_filter([
                __('nowpayments.checkout_status') => data_get($metadata, 'nowpayments.state'),
                __('nowpayments.provider_payment_id') => data_get($metadata, 'nowpayments.payment_id'),
                __('nowpayments.last_checked') => data_get($metadata, 'nowpayments.last_reconciled_at', data_get($metadata, 'nowpayments.last_checked_at')),
                __('nowpayments.reconcile_error') => data_get($metadata, 'nowpayments.reconcile_error'),
            ]);
        }

        return view('admin::payments.show.index', [
            'paymentData' => $paymentData,
            'metadata' => $metadata,
        ]);
    }
}
