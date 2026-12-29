<?php

namespace App\Services\Issuing;

use App\Enums\Wallet\TransactionDirection;
use App\Enums\Wallet\TransactionType;
use App\Models\User;
use App\Models\VirtualCard;
use App\Models\VirtualCardProfile;
use App\Models\Wallet;
use App\Services\Wallet\WalletPostingService;
use App\Settings\VirtualCardSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class CardOrders
{
    public function __construct(
        private VirtualCardSettings $settings,
        private Airwallex $airwallex,
        private CardReservations $reservations,
        private WalletPostingService $ledger,
    ) {}

    public function create(User $user, array $input): VirtualCard
    {
        return DB::transaction(function () use ($user, $input) {
            $wallet = $user->wallet()->lockForUpdate()->firstOrFail();
            $cards = VirtualCard::where('user_id', $user->id);
            $existing = (clone $cards)->where('client_request_id', $input['request_id'])->first();
            if ($existing) {
                return $existing;
            }

            $mode = $this->settings->airwallex_mode;
            $config = $this->settings->profile($mode);
            $this->check(($input['provider_mode'] ?? 'test') === $mode, 'provider_mode', 'mode_changed');
            abort_unless($this->settings->ordering(), 409, __('virtual_cards.ordering_off'));
            $active = $cards->where('provider_mode', $mode)->whereNotIn('status', VirtualCard::TERMINAL);
            $this->check(! (clone $active)->where('status', 'processing')->exists(), 'request_id', 'order_processing');
            $this->check($active->count() < $config['max_cards'], 'request_id', 'quota');
            $this->check((int) $input['fee_cents'] === $config['fee_cents'], 'fee_cents', 'fee_changed');
            $this->check($input['limit_cents'] <= $config['limit_cents'], 'limit_cents', 'limit_invalid');
            $this->check($wallet->currency === 'USD' && ! $wallet->payment_review_required
                && ($mode === 'test' || $this->ledger->availableCents($wallet) >= $config['fee_cents']), 'fee_cents', 'balance_low');

            $owner = ['user_id' => $user->id, 'provider_mode' => $mode];
            $profile = VirtualCardProfile::where($owner)->first();
            if (! $profile || $profile->status === 'rejected') {
                $this->check(isset($input['holder']), 'holder', 'holder_required');
                $holder = $input['holder'];
                $submission = [
                    'type' => 'INDIVIDUAL',
                    'email' => $user->email,
                    'individual' => [
                        'name' => ['first_name' => $holder['first_name'], 'last_name' => $holder['last_name']],
                        'date_of_birth' => $holder['date_of_birth'],
                        'address' => array_filter(array_intersect_key($holder, array_flip(['country', 'city', 'line1', 'postcode', 'state']))),
                        'express_consent_obtained' => 'yes',
                    ],
                ];
                VirtualCardProfile::updateOrCreate($owner, [
                    'submission' => $submission, 'status' => 'queued', 'consented_at' => now(),
                ]);
            } elseif (in_array($profile->status, ['incomplete', 'disabled', 'deleted'], true)) {
                $this->check(false, 'holder', 'holder_review');
            }

            $card = VirtualCard::create([
                'id' => (string) Str::uuid(),
                'user_id' => $user->id,
                'wallet_id' => $wallet->id,
                'provider_mode' => $mode,
                'wallet_posting' => $mode === 'live',
                'client_request_id' => $input['request_id'],
                'status' => 'processing',
                'nickname' => $input['nickname'],
                'purpose' => $input['purpose'],
                'limit_cents' => $input['limit_cents'],
                'interval' => $input['interval'],
                'fee_cents' => $config['fee_cents'],
                'program' => ['purpose' => $config['program']],
            ]);
            $this->reservations->set($wallet, $card, 'fee:'.$card->id, $card->fee_cents);

            return $card;
        }, 3);
    }

    public function sync(VirtualCard $card): void
    {
        if (! $this->settings->configured($card->provider_mode)) {
            return;
        }
        Cache::lock('virtual-card:'.$card->id, 45)->get(function () use ($card) {
            $card->refresh();
            try {
                if ($card->provider_id) {
                    $this->apply($card, $this->airwallex->request('GET', 'cards/'.rawurlencode($card->provider_id), mode: $card->provider_mode));
                } elseif ($card->status === 'processing') {
                    $this->issue($card);
                }
            } catch (AirwallexUnavailable) {
                $card->update(['last_synced_at' => now()]);
            }
        });
    }

    private function issue(VirtualCard $card): void
    {
        if ($card->issue !== 'issuance_submitted' && ! $this->settings->ordering($card->provider_mode)) {
            $this->fail($card, 'ordering_off');
            return;
        }
        $profile = VirtualCardProfile::where('user_id', $card->user_id)->where('provider_mode', $card->provider_mode)->firstOrFail();
        $profile = $this->syncHolder($profile);
        if (in_array($profile->status, ['incomplete', 'disabled', 'deleted', 'rejected'], true)) {
            $this->fail($card, 'holder_review');
            return;
        }
        if ($profile->status !== 'ready') {
            $card->update(['issue' => 'holder_'.$profile->status, 'last_synced_at' => now()]);
            return;
        }

        // An ambiguous initial request remains recoverable, including after ordering is paused.
        if ($card->issue !== 'issuance_submitted' && ! $this->settings->ordering($card->provider_mode)) {
            $this->fail($card, 'ordering_off');
            return;
        }
        $wasSubmitted = $card->issue === 'issuance_submitted';
        if (! $wasSubmitted && $card->provider_mode === 'live' && ! $this->airwallex->remoteAuthorizationReady('live')) {
            $this->fail($card, 'configure_remote');

            return;
        }
        $config = $this->settings->profile($card->provider_mode);
        $card->update(['issue' => 'issuance_submitted', 'last_synced_at' => now()]);
        try {
            $response = $this->airwallex->request('POST', 'cards/create', [
                'request_id' => $card->id,
                'cardholder_id' => $profile->provider_id,
                'created_by' => $config['created_by'] ?: implode(' ', $profile->submission['individual']['name']),
                'form_factor' => 'VIRTUAL',
                'is_personalized' => true,
                'program' => $card->program,
                'nick_name' => $card->nickname,
                'authorization_controls' => self::controls($card->limit_cents, $card->interval, $config['limit_currency']),
            ], $card->provider_mode);
        } catch (AirwallexUnavailable $error) {
            if ($error->rejected && ! $wasSubmitted) {
                $this->fail($card, 'issuer_rejected');
            } elseif ($wasSubmitted && in_array($error->status, [400, 409, 422], true) && $this->findSubmittedCard($card, $profile)) {
                return;
            }
            throw $error;
        }
        if (! filled($response['card_id'] ?? null) && $wasSubmitted) {
            $this->findSubmittedCard($card, $profile);
            return;
        }
        $this->apply($card, $response);
    }

    private function findSubmittedCard(VirtualCard $card, VirtualCardProfile $profile): bool
    {
        $result = $this->airwallex->request('GET', 'cards', [
            'cardholder_id' => $profile->provider_id,
            'nick_name' => $card->nickname,
            'from_created_at' => $card->created_at->copy()->subMinutes(5)->utc()->toIso8601String(),
            'to_created_at' => now()->utc()->toIso8601String(),
            'page_size' => 10,
        ], $card->provider_mode);
        foreach ($result['items'] ?? [] as $item) {
            if (! CardActivity::validId($item['card_id'] ?? null)) {
                continue;
            }
            $details = $this->airwallex->request('GET', 'cards/'.rawurlencode($item['card_id']), mode: $card->provider_mode);
            if (($details['request_id'] ?? null) === $card->id && ($details['cardholder_id'] ?? null) === $profile->provider_id) {
                $this->apply($card, $details);

                return true;
            }
        }

        return false;
    }

    private function syncHolder(VirtualCardProfile $profile): VirtualCardProfile
    {
        if ($profile->status === 'ready' || in_array($profile->status, ['incomplete', 'disabled', 'deleted', 'rejected'], true)) {
            return $profile;
        }
        if ($profile->provider_id) {
            $response = $this->airwallex->request('GET', 'cardholders/'.rawurlencode($profile->provider_id), mode: $profile->provider_mode);
        } elseif ($profile->status === 'queued') {
            $profile->update(['status' => 'submitted']);
            try {
                $response = $this->airwallex->request('POST', 'cardholders/create', $profile->submission, $profile->provider_mode);
            } catch (AirwallexUnavailable $error) {
                if ($error->rejected) {
                    $profile->update(['status' => 'rejected', 'submission' => null]);
                }
                throw $error;
            }
        } else {
            $search = $this->airwallex->request('GET', 'cardholders', ['email' => $profile->submission['email']], $profile->provider_mode);
            $matches = collect($search['items'] ?? [])->filter(function (array $item) use ($profile) {
                return strcasecmp($item['email'] ?? '', $profile->submission['email']) === 0
                    && ($item['individual']['date_of_birth'] ?? null) === $profile->submission['individual']['date_of_birth']
                    && ($item['individual']['name']['first_name'] ?? null) === $profile->submission['individual']['name']['first_name']
                    && ($item['individual']['name']['last_name'] ?? null) === $profile->submission['individual']['name']['last_name'];
            });
            if ($matches->count() !== 1 || ($search['has_more'] ?? false)) {
                return $profile;
            }
            $response = $matches->first();
        }
        if (filled($response['cardholder_id'] ?? null)) {
            $profile->update([
                'provider_id' => $response['cardholder_id'],
                'status' => strtolower($response['status'] ?? 'pending'),
            ]);
        }

        return $profile;
    }

    public static function controls(int $cents, string $interval, string $currency = 'USD'): array
    {
        return [
            'allowed_transaction_count' => 'MULTIPLE',
            'allowed_currencies' => ['USD'],
            'transaction_limits' => ['currency' => $currency, 'limits' => [['amount' => $cents / 100, 'interval' => $interval]]],
            'blocked_transaction_usages' => [
                ['transaction_scope' => 'CASH_WITHDRAWAL', 'usage_scope' => 'ALL'],
                ['transaction_scope' => 'ACCOUNT_FUNDING', 'usage_scope' => 'ALL'],
            ],
        ];
    }

    public function change(VirtualCard $card, array $payload): VirtualCard
    {
        $result = Cache::lock('virtual-card:'.$card->id, 45)->get(function () use ($card, $payload) {
            $card->refresh();
            $provider = $this->airwallex->request('GET', 'cards/'.rawurlencode($card->provider_id), mode: $card->provider_mode);
            $this->apply($card, $provider);
            $card->refresh();
            $target = strtolower($payload['card_status'] ?? '');
            if ($card->status === $target) {
                return $card;
            }
            $allowed = match ($payload['card_status'] ?? null) {
                'ACTIVE' => ['inactive'],
                'CLOSED' => ['active', 'inactive', 'blocked', 'lost', 'stolen'],
                default => ['active', 'inactive'],
            };
            abort_unless(in_array($card->status, $allowed, true), 409, __('virtual_cards.action_unavailable'));
            $response = $this->airwallex->request('POST', 'cards/'.rawurlencode($card->provider_id).'/update', $payload, $card->provider_mode);
            $this->apply($card, $response);

            return $card->refresh();
        });
        abort_unless($result instanceof VirtualCard, 409, __('virtual_cards.order_processing'));

        return $result;
    }

    private function apply(VirtualCard $card, array $response): void
    {
        if (! CardActivity::validId($response['card_id'] ?? null)
            || (isset($response['form_factor']) && $response['form_factor'] !== 'VIRTUAL')
            || ($card->provider_id && $card->provider_id !== $response['card_id'])) {
            return;
        }

        DB::transaction(function () use ($card, $response) {
            $wallet = Wallet::lockForUpdate()->findOrFail($card->wallet_id);
            $card->refresh();
            $status = strtolower($response['card_status'] ?? 'pending');
            if (! in_array($status, ['active', 'inactive', 'failed', 'closed', 'blocked', 'lost', 'stolen', 'expired'], true)) {
                $status = $card->status === 'processing' ? 'processing' : $card->status;
            }
            $issue = $status === 'failed' ? 'issuer_rejected' : null;
            $feeRef = 'fee:'.$card->id;
            if ($this->reservations->held($feeRef) > 0) {
                if (in_array($status, VirtualCard::TERMINAL, true)) {
                    $this->reservations->set($wallet, $card, $feeRef, 0);
                } elseif (in_array($status, ['active', 'inactive'], true)) {
                    $this->reservations->set($wallet, $card, $feeRef, 0);
                    if ($card->wallet_posting && $this->ledger->availableCents($wallet) < $card->fee_cents) {
                        $this->reservations->set($wallet, $card, $feeRef, $card->fee_cents);
                        $status = 'processing';
                        $issue = 'fee_review';
                    } elseif ($card->wallet_posting) {
                        $this->ledger->postLocked($wallet, $card->fee_cents, TransactionDirection::OUTGOING,
                            TransactionType::PAYMENT, ['source' => ['name' => 'Airwallex'], 'reason' => 'virtual_card_order'], 'virtual-card:'.$feeRef, 'USD');
                    }
                }
            }
            preg_match('/[0-9]{4}$/D', (string) ($response['card_number'] ?? ''), $digits);
            $limit = $response['authorization_controls']['transaction_limits']['limits'][0] ?? [];
            $card->update([
                'provider_id' => $response['card_id'],
                'status' => $status,
                'issue' => $issue,
                'last_four' => $digits[0] ?? $card->last_four,
                'name_on_card' => Str::limit((string) ($response['name_on_card'] ?? $card->name_on_card), 160, ''),
                'brand' => Str::limit((string) ($response['brand'] ?? $card->brand), 24, ''),
                'limit_cents' => isset($limit['amount']) ? (int) round($limit['amount'] * 100) : $card->limit_cents,
                'interval' => $limit['interval'] ?? $card->interval,
                'last_synced_at' => now(),
            ]);
        }, 3);
    }

    private function fail(VirtualCard $card, string $issue): void
    {
        DB::transaction(function () use ($card, $issue) {
            $wallet = Wallet::lockForUpdate()->findOrFail($card->wallet_id);
            $this->reservations->set($wallet, $card, 'fee:'.$card->id, 0);
            $card->update(['status' => 'failed', 'issue' => $issue, 'last_synced_at' => now()]);
        }, 3);
    }

    private function check(bool $valid, string $field, string $message): void
    {
        if (! $valid) {
            throw ValidationException::withMessages([$field => __('virtual_cards.'.$message)]);
        }
    }
}
