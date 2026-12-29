<?php

namespace App\Services\Payment\Binance;

use App\Models\BinanceDeposit;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

class BinanceReconciler
{
    public function __construct(private BscReceipt $chain, private BinanceDepositService $service) {}

    public function bind(string $uuid, int $owner, User $reviewer, string $sender, string $evidence): void
    {
        abort_unless($reviewer->isAdmin() || $reviewer->isRoot(), 403);
        abort_unless($owner !== $reviewer->id && BinanceDepositService::validAddress($sender)
            && strlen(trim($evidence)) >= 20 && strlen($evidence) <= 1000, 422);
        DB::transaction(function () use ($uuid, $owner, $reviewer, $sender, $evidence) {
            $order = BinanceDeposit::whereHas('payment', fn ($q) => $q->where('payment_uuid', $uuid)
                ->where('user_id', $owner))->lockForUpdate()->firstOrFail();
            abort_unless($order->state === 'awaiting_payment' && $order->quote_expires_at->isFuture()
                && strtolower($order->address) !== strtolower($sender), 409);
            DB::table('binance_sender_bindings')->insert([
                'deposit_id' => $order->id, 'user_id' => $owner, 'reviewer_id' => $reviewer->id,
                'sender' => strtolower($sender), 'evidence' => $evidence, 'created_at' => now(),
            ]);
        });
    }

    public function reconcile(BinanceDeposit $order): void
    {
        $binding = DB::table('binance_sender_bindings')->where('deposit_id', $order->id)->first();
        $provider = config('payment.providers.binance');
        if (!$binding || empty($provider['status']) || $order->state !== 'under_review'
            || $order->coin !== 'USDT' || $order->network !== 'BSC'
            || strtolower($order->address) !== strtolower($provider['address'])
            || $order->payment->user_id != $binding->user_id || $order->payment->currency !== 'USD'
            || $order->payment->user->wallet?->currency !== 'USD'
            || $order->submitted_at->gt($order->quote_expires_at)
            || !BigDecimal::of($order->crypto_amount)->isEqualTo($order->payment->amount)) return;

        $block = $this->chain->verify($order, $binding->sender, strtotime($binding->created_at.' '.config('app.timezone')));
        if (!$block) return;

        DB::transaction(function () use ($order, $binding, $block) {
            $locked = BinanceDeposit::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($locked->state !== 'under_review' || $locked->transaction_hash !== $order->transaction_hash
                || $locked->payment->user_id != $binding->user_id) return;
            $this->service->review($locked, User::findOrFail($binding->reviewer_id), true,
                "Automatic BSC USDT verification. Finalized block $block. Sender $binding->sender. Ownership: $binding->evidence");
        });
    }

    public function mailHint(string $raw): bool
    {
        [$headers, $body] = array_pad(explode("\n\n", str_replace("\r\n", "\n", $raw), 2), 2, '');
        if (!preg_match('/^From: .*do-not-reply@ses\.binance\.com>?$/mi', $headers)
            || !preg_match('/^Subject: .*USDT Deposit Confirmed/mi', $headers)) return false;
        if (preg_match('/^Content-Transfer-Encoding: base64/mi', $headers)) $body = base64_decode($body, true) ?: '';
        return (bool) preg_match('/deposit of [0-9.]+ USDT is now available/i', strip_tags($body));
    }
}
