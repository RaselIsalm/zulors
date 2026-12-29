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

        return view('admin::payments.show.index', [
            'paymentData' => $paymentData,
            'metadata' => $paymentData->metadata,
        ]);
    }
}
