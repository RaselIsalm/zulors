<?php

namespace App\Http\Controllers\Payment\Callback;

use Throwable;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Services\Payment\StripeCheckoutPayment;

class StripeCallbackController extends Controller
{
    public function handleSuccess(Request $request, StripeCheckoutPayment $checkout)
    {
        $status = 'pending';
        $payment = null;
        $sessionId = $request->query('session_id');

        try {
            if (is_string($sessionId) && $sessionId !== '') {
                $payment = $checkout->payment($sessionId);
                if (! $payment?->status->isCompleted()) {
                    $payment = $checkout->confirm($checkout->retrieve($sessionId));
                }
                $status = match (true) {
                    $payment->status->isCompleted() => 'success',
                    $payment->status->isPending() => 'pending',
                    default => 'failed',
                };
            }
        } catch (Throwable $error) {
            payment_log($error->getMessage());
            $status = 'failed';
        }

        if ($campaignId = data_get($payment?->metadata, 'campaign_id')) {
            return redirect()->route('business.ads.show', [
                'adId' => $campaignId,
                'deposit' => $payment->payment_uuid,
            ])->with('campaign-deposit-error', $status === 'failed' ? $payment->payment_uuid : null);
        }

        return redirect()->to(url("/wallet?payment={$status}"));
    }

    public function handleCancel(Request $request)
    {
        $campaignId = $request->integer('campaign');
        if ($campaignId && $request->hasValidSignature()) {
            return redirect()->route('business.ads.show', $campaignId)
                ->with('campaign-action', __('Deposit canceled. You can add funds again when ready.'));
        }

        return redirect()->to(url('/wallet?payment=cancelled'));
    }
}
