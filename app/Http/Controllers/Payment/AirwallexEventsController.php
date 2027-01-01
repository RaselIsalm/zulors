<?php

namespace App\Http\Controllers\Payment;

use App\Jobs\ProcessAirwallexReceipt;
use App\Services\Issuing\CardActivity;
use App\Settings\VirtualCardSettings;
use Illuminate\Http\Request;

final class AirwallexEventsController
{
    public function webhook(Request $request, VirtualCardSettings $settings, CardActivity $activity, string $mode)
    {
        abort_unless($settings->configured($mode), 404);
        $config = $settings->profile($mode);
        $timestamp = (string) $request->header('x-timestamp');
        $secret = $config['webhook_secret'];
        abort_unless(filled($secret) && $this->fresh($timestamp) && hash_equals(
            hash_hmac('sha256', $timestamp.$request->getContent(), $secret),
            (string) $request->header('x-signature'),
        ), 403);
        $name = (string) $request->input('name');
        $object = $request->input('data.object') ?? $request->input('data', []);
        $id = $request->input('id');
        if (str_starts_with($name, 'issuing.card_transaction.')) {
            $kind = 'transaction';
            $resource = $object['id'] ?? $object['card_transaction_id'] ?? null;
        } elseif (str_starts_with($name, 'issuing.card.')) {
            $kind = 'card';
            $resource = $object['card_id'] ?? null;
        } else {
            return response()->json(['received' => true]);
        }
        $account = $request->input('account_id');
        // A webhook may report the numeric account ID while login uses its open ID.
        // The worker always retrieves the referenced resource with this mode's scoped credentials.
        abort_unless($this->matchesAccount($account, $config)
            || (is_string($account) && preg_match('/^\d{1,32}$/D', $account) === 1
                && $account === config("issuing.$mode.webhook_account") && $config['account_id'] === config("issuing.$mode.account")), 403);
        abort_unless(CardActivity::validId($id) && CardActivity::validId($resource), 422);
        $key = CardActivity::modeKey($mode, 'webhook:'.$id);
        if ($activity->record($key, $resource, $kind)) {
            try {
                ProcessAirwallexReceipt::dispatch($key);
            } catch (\Throwable $error) {
                // The signed receipt is already durable. The scheduler retries unprocessed rows.
                report($error);
            }
        }

        return response()->json(['received' => true]);
    }

    public function authorizeCard(Request $request, VirtualCardSettings $settings, CardActivity $activity, string $mode)
    {
        abort_unless($settings->configured($mode), 404);
        $config = $settings->profile($mode);
        $nonce = (string) $request->header('x-nonce');
        $secret = $config['remote_secret'];
        abort_unless(filled($secret) && strlen($nonce) <= 160 && str_contains($nonce, '.')
            && $this->fresh(explode('.', $nonce, 2)[0])
            && hash_equals(base64_encode(hash_hmac('sha256', $nonce, $secret, true)), (string) $request->header('x-signature')), 403);

        $data = $request->validate([
            'version' => ['required', 'in:2'],
            'account_id' => ['required', 'string'],
            'card_id' => ['required', 'string', 'max:100'],
            'card_transaction_event_id' => ['required', 'string', 'max:100'],
            'card_transaction_id' => ['required', 'string', 'max:100'],
            'transaction_type' => ['required', 'string'],
            'transaction_category' => ['sometimes', 'string'],
            'transaction_currency' => ['required', 'string'],
            'transaction_amount' => ['required', 'numeric'],
            'billing_order' => ['sometimes', 'array'],
            'billing_order.*.currency' => ['required', 'string', 'size:3'],
        ]);
        abort_unless($this->matchesAccount($data['account_id'], $config)
            && CardActivity::validId($data['card_transaction_event_id'])
            && CardActivity::validId($data['card_transaction_id'])
            && CardActivity::validId($data['card_id']), 403);
        $approve = $activity->authorize($data, $nonce, $mode);

        return response()->json([
            'card_transaction_event_id' => $data['card_transaction_event_id'],
            'response_status' => $approve ? 'AUTHORIZED' : 'DECLINED',
            'status_reason' => $approve ? 'Wallet funds reserved' : 'Wallet authorization declined',
        ]);
    }

    private function matchesAccount(mixed $account, array $config): bool
    {
        $expected = $config['account_id'] ?: $config['login_as'];

        return is_string($account) && preg_match('/^acct_[a-zA-Z0-9]{1,80}$/D', $account) === 1
            && $account === $expected;
    }

    private function fresh(string $timestamp): bool
    {
        return preg_match('/^\d{13}$/D', $timestamp) === 1 && abs(now()->getTimestampMs() - (int) $timestamp) <= 300000;
    }
}
