<?php

namespace App\Http\Controllers\Api\User\Wallet;

use Exception;
use App\Support\Num;
use App\Models\Wallet;
use App\Rules\X\XRule;
use App\Services\Issuing\CardReservations;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use App\Http\Controllers\Controller;
use App\Enums\Wallet\TransactionType;
use App\Services\Wallet\WalletService;
use App\Services\Ad\AdRewardService;
use App\Services\Ad\CampaignLifecycle;
use App\Services\Ad\FixedViewCampaignBudget;
use Illuminate\Support\Facades\Validator;
use App\Services\Wallet\WalletPostingService;
use App\Traits\Http\Api\SupportsApiResponses;
use App\Services\Currency\Fiat\FiatCurrencyService;
use App\Http\Resources\User\Wallet\TransactionCollection;
use App\Http\Resources\User\Wallet\TransferReceiverResource;
use App\Notifications\User\Wallet\PaymentReceivedNotification;

class WalletController extends Controller
{
    use SupportsApiResponses;

    public function getData(Request $request)
    {
        $owner = me()->load('wallet');
        $wallet = $owner->wallet;
        $rewardService = app(AdRewardService::class);

        $fiatCurrencyService = app(FiatCurrencyService::class);

        return $this->responseSuccess([
            'data' => array_merge($rewardService->getWalletSummary($owner), [
                'reward_progress' => $rewardService->getRewardProgress(me()),
                'pending_card_cents' => $wallet->virtual_card_reserved_cents > 0
                    ? app(CardReservations::class)->pendingSpend($wallet) : 0,
                'viewer_id' => $wallet->user_id,
                'virtual_cards' => \App\Settings\VirtualCardSettings::available(),
                'wallet_number' => $wallet->wallet_number,
                'currency' => $fiatCurrencyService->getCurrencyData($wallet->currency)->toArray()
            ])
        ])->header('Cache-Control', 'private, no-store');
    }

    public function claimReward()
    {
        try {
            app(AdRewardService::class)->claimCurrentReward(me());

            return $this->responseSuccess([
                'data' => [
                    'reward_progress' => app(AdRewardService::class)->getRewardProgress(me()->refresh()),
                    'wallet' => app(AdRewardService::class)->getWalletSummary(me()->refresh()),
                ],
                'message' => 'Monthly reward claimed successfully.',
            ]);
        } catch (Exception $e) {
            return $this->responseValidationError([
                'message' => $e->getMessage(),
                'errors' => ['reward' => [$e->getMessage()]],
            ]);
        }
    }

    public function getPaymentProviders()
    {
        return $this->responseSuccess([
            'data' => $this->getActiveProviders()->map(function($provider) {
                return [
                    'name' => $provider['name'],
                    'logo' => asset($provider['logo']),
                    'id' => $provider['driver'],
                    ...($provider['driver'] === 'nowpayments' ? array_intersect_key($provider, array_flip(['min_amount','max_amount','fixed_charge','percent_charge'])) : []),
                    ...($provider['driver'] === 'binance' ? ['min_amount' => 5, 'max_amount' => (float) config('wallet.deposit.max_amount', 1000000)] : [])
                ];
            })->values()->toArray()
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }

    public function nowPaymentsCurrencies(\App\Services\Payment\Drivers\NowPaymentsDriver $driver)
    {
        abort_unless($this->getActiveProviders()->contains('driver', 'nowpayments'), 404);
        try {
            return $this->responseSuccess(['data' => $driver->currencies()]);
        } catch (\Illuminate\Http\Client\HttpClientException|\UnexpectedValueException) {
            abort(503, __('nowpayments.checkout_unavailable'));
        }
    }

    public function createDepositPayment(Request $request, WalletService $walletService)
    {
        $activeProviders = $this->getActiveProviders();
        $campaignDeposit = $request->filled('campaign_id');
        $minimum = $campaignDeposit ? config('wallet.deposit.campaign_min_amount', 1) : config('wallet.deposit.min_amount');

        if ($request->provider === 'binance') $minimum = 5;
        if ($request->provider === 'nowpayments') {
            $minimum = config('payment.providers.nowpayments.min_amount', $minimum);
        }

        $maximum = $request->provider === 'nowpayments'
            ? config('payment.providers.nowpayments.max_amount', 1000000) : config('wallet.deposit.max_amount');
        $validator = Validator::make(data: $request->only('amount', 'provider', 'campaign_id', 'request_id', 'pay_currency'), rules: [
            'amount' => ['required', 'numeric', ...($campaignDeposit || in_array($request->provider, ['binance', 'nowpayments'], true) ? ['decimal:0,2'] : []), XRule::join('min', $minimum), XRule::join('max', $maximum)],
            'provider' => ['required', 'string', Rule::in($activeProviders->pluck('driver')->toArray())],
            'campaign_id' => ['nullable', 'integer', 'min:1'],
            'pay_currency' => ['exclude_unless:provider,nowpayments', 'nullable', 'string', 'regex:/^[a-z0-9]{2,40}$/D'],
            'request_id' => ['exclude_unless:provider,nowpayments', 'nullable', 'uuid']
        ], attributes: [
            'amount' => __('labels.amount'),
            'provider' => __('labels.provider')
        ]);

        if ($validator->fails()) {
            $this->throwValidationError($validator);
        }

        $campaignId = null;
        $providerData = $activeProviders->get($request->provider);
        if ($campaignDeposit) {
            $campaign = me()->advertising()->campaigns()->findOrFail($validator->validated()['campaign_id']);
            abort_unless(config('ads.campaign_fixed_view_enabled') && config('wallet.enabled')
                && FixedViewCampaignBudget::usesPartialFunding($campaign)
                && FixedViewCampaignBudget::canResume($campaign)
                && app(CampaignLifecycle::class)->hasEligibleCreative($campaign), 409, __('This campaign cannot receive a top-up.'));

            $currency = $providerData['currency'] ?? (config('app.default_currency') ?: 'USD');
            abort_unless($request->provider === 'stripe' && strtoupper($currency) === 'USD'
                && me()->wallet?->currency === 'USD', 422, __('A USD wallet and Stripe are required for campaign top-ups.'));
            $campaignId = $campaign->id;
        }

        try {
            $responseData = [];
            $missingCredentials = $this->missingProviderCredentials($providerData);

            if(! empty($missingCredentials)) {
                $message = __('wallet.validation.deposit.provider_not_configured', [
                    'provider' => $providerData['name'] ?? __('labels.provider')
                ]);

                return $this->responseValidationError([
                    'message' => $message,
                    'errors' => [
                        'provider' => [$message]
                    ]
                ]);
            }

            $requestKey = $request->header('Idempotency-Key') ?? $validator->validated()['request_id'] ?? null;
            $paymentIntentResult = $walletService->setUserData(me())
                ->initiateDeposit($request->amount, [
                    ...$providerData,
                    'pay_currency' => $validator->validated()['pay_currency'] ?? null,
                    ...($requestKey !== null ? ['request_idempotency_key' => $requestKey] : []),
                ], $campaignId);

            if(! $paymentIntentResult->success) {
                $message = $paymentIntentResult->message ?: __('wallet.validation.deposit.intent_failed');

                return $this->responseValidationError([
                    'message' => $message,
                    'errors' => [
                        'provider' => [$message]
                    ]
                ]);
            }

			if ($paymentIntentResult->isHostedCheckout()) {
				$responseData = [
					'is_hosted_checkout' => true,
					'checkout_url' => $paymentIntentResult->url,
                    ...($request->provider === 'nowpayments' ? [
                        'order_id' => $paymentIntentResult->data['order_id'],
                        'quote' => $paymentIntentResult->data['quote'] ?? null,
                        'server_time' => time(),
                    ] : []),
				];
			}

            return $this->responseSuccess([
                'data' => $responseData
            ])->header('Cache-Control', 'private, no-store');
        } catch (Exception $e) {
            return $this->responseValidationError([
                'message' => $e->getMessage(),
                'errors' => [
                    'provider' => [$e->getMessage()]
                ]
            ]);
        }
    }

    public function getTransactions(Request $request)
    {
        $wallet = me()->wallet;

        // Read the ledger and unposted claims in one consistent snapshot.
        $groups = \Illuminate\Support\Facades\DB::transaction(function () use ($wallet) {
            $today = now()->startOfDay();
            $week = $today->copy()->startOfWeek();
            $month = $today->copy()->startOfMonth();
            $groups = ['today' => collect(), 'this_week' => collect(), 'this_month' => collect(), 'other' => collect()];
            $recent = $week->min($month);
            $entries = $wallet->transactions()->where('created_at', '>=', $recent)->get()
                ->concat($wallet->transactions()->where('created_at', '<', $recent)->latest('id')->limit(30)->get());

            // Pending wallet sends have no ledger posting until issuer confirmation.
            $intent = \Illuminate\Support\Facades\DB::table('linked_wallet_debits')->where('wallet_id', $wallet->id)
                ->where('status', 'pending')->first(['operation', 'amount_cents', 'created_at']);
            if ($intent) {
                $entries->push(new \App\Models\WalletTransaction([
                    'id' => -2000000000000 - $wallet->id, 'wallet_id' => $wallet->id,
                    'amount' => $intent->amount_cents / 100, 'currency' => $wallet->currency,
                    'commission' => 0, 'is_internal' => false,
                    'transaction_type' => match ($intent->operation) {
                        'transfer' => TransactionType::TRANSFER,
                        'cashout' => TransactionType::WITHDRAW,
                        default => TransactionType::ADJUSTMENT,
                    },
                    'direction' => \App\Enums\Wallet\TransactionDirection::OUTGOING,
                    'status' => \App\Enums\Wallet\TransactionStatus::PENDING,
                    'metadata' => [], 'created_at' => \Illuminate\Support\Carbon::parse($intent->created_at)->timestamp,
                ]));
            }

            $orderIds = $entries->map(fn ($entry) => data_get($entry->metadata, 'nowpayments_order_id'))->filter();
            if ($orderIds->isNotEmpty()) {
                $orders = \App\Models\Payment::where('user_id', $wallet->user_id)->where('payment_method', 'nowpayments')
                    ->whereIn('payment_uuid', $orderIds)->get()->keyBy('payment_uuid');
                foreach ($entries as $entry) {
                    $order = $orders->get(data_get($entry->metadata, 'nowpayments_order_id'));
                    if (!$order) continue;
                    $entry->metadata = array_merge($entry->metadata, [
                        'nowpayments_detail' => \App\Services\Payment\NowPayments\NowPaymentsCheckout::detailState($order),
                        'nowpayments_receipt' => \App\Services\Payment\NowPayments\NowPaymentsCheckout::walletReceipt($order),
                    ]);
                }
            }

            // Pending claims are display-only. Only approval writes to the ledger.
            $claims = \App\Models\BinanceDeposit::with('payment')
                ->whereHas('payment', fn ($query) => $query->where('user_id', $wallet->user_id)
                    ->where('payment_method', 'binance')->where('payment_type', \App\Enums\Payment\PaymentType::DEPOSIT))
                ->whereNotNull('submitted_at')->latest('submitted_at');
            $claims = (clone $claims)->whereIn('state', ['under_review', 'processing'])->get()
                ->concat((clone $claims)->where('state', 'rejected')->where('submitted_at', '>=', $recent)->get())
                ->concat((clone $claims)->where('state', 'rejected')->where('submitted_at', '<', $recent)->limit(30)->get());
            foreach ($claims as $claim) {
                $entries->push(new \App\Models\WalletTransaction([
                    'id' => -$claim->id, 'wallet_id' => $wallet->id, 'amount' => $claim->payment->amount,
                    'currency' => $claim->payment->currency, 'commission' => 0, 'is_internal' => false,
                    'transaction_type' => TransactionType::DEPOSIT,
                    'direction' => \App\Enums\Wallet\TransactionDirection::INCOMING,
                    'status' => $claim->state === 'rejected' ? \App\Enums\Wallet\TransactionStatus::FAILED
                        : \App\Enums\Wallet\TransactionStatus::PENDING,
                    'metadata' => [
                        'source' => ['name' => 'Binance'], 'binance_hash' => $claim->transaction_hash,
                        ...($claim->binance_reference ? [
                            'binance_reference' => $claim->binance_reference,
                            'binance_paid_at' => $claim->binance_paid_at->timestamp,
                            'binance_order_id' => $claim->payment->payment_uuid,
                            'binance_processing' => $claim->state === 'processing',
                        ] : []),
                    ],
                    'created_at' => $claim->submitted_at->timestamp,
                ]));
            }
            $checkoutAttempts = \App\Models\Payment::query()
                ->where('user_id', $wallet->user_id)
                ->where('payment_method', 'nowpayments')
                ->where('payment_type', \App\Enums\Payment\PaymentType::DEPOSIT)
                ->whereIn('status', ['pending', 'failed', 'expired', 'cancelled'])
                ->latest('id')->limit(50)->get();

            foreach ($checkoutAttempts as $attempt) {
                if ($attempt->status->isPending() && data_get($attempt->metadata,'nowpayments.next_check_at', '') <= now()->toDateTimeString()) {
                    \App\Jobs\Payment\ReconcilePendingNowPaymentsDeposit::dispatch($attempt->id)->afterCommit();
                }
                $entries->push(new \App\Models\WalletTransaction([
                    'id' => -1000000000000 - $attempt->id, 'wallet_id' => $wallet->id, 'amount' => $attempt->amount,
                    'currency' => $attempt->currency, 'commission' => 0, 'is_internal' => false,
                    'transaction_type' => TransactionType::DEPOSIT,
                    'direction' => \App\Enums\Wallet\TransactionDirection::INCOMING,
                    'status' => $attempt->status->isPending() ? \App\Enums\Wallet\TransactionStatus::PENDING
                        : \App\Enums\Wallet\TransactionStatus::FAILED,
                    'metadata' => [
                        'source' => ['name' => $attempt->provider_name],
                        'checkout_order_id' => $attempt->payment_uuid,
                        'nowpayments_receipt' => \App\Services\Payment\NowPayments\NowPaymentsCheckout::walletReceipt($attempt),
                        'nowpayments_detail' => \App\Services\Payment\NowPayments\NowPaymentsCheckout::detailState($attempt),
                    ],
                    'created_at' => $attempt->created_at->getTimestamp(),
                ]));
            }

            $timestamp = static function ($entry): int {
                $value = $entry->created_at->getTimestamp();
                return is_numeric($value) ? (int) $value : \Illuminate\Support\Carbon::parse($value)->timestamp;
            };
            foreach ($entries->sortByDesc(fn ($entry) => [$timestamp($entry), $entry->id < 0, abs($entry->id)]) as $entry) {
                $date = $timestamp($entry);
                $key = match (true) {
                    $date >= $today->timestamp => 'today',
                    $date >= $week->timestamp => 'this_week',
                    $date >= $month->timestamp => 'this_month',
                    default => 'other',
                };
                if ($key !== 'other' || $groups[$key]->count() < 30 || $entry->status === \App\Enums\Wallet\TransactionStatus::PENDING) {
                    $groups[$key]->push($entry);
                }
            }
            return array_map(fn ($items) => TransactionCollection::make($items), $groups);
        });

        return $this->responseSuccess(['data' => $groups])->header('Cache-Control', 'private, no-store');
    }

    public function getReceivers(Request $request)
    {
        $request->validate([
            'wallet_number' => ['required', 'string', 'max:255']
        ]);

        $walletNumber = $request->get('wallet_number');
        $walletData = Wallet::excludeSelf()->whereWalletNumber($walletNumber)->with('user')->first();

        if(empty($walletData)) {
            return $this->responseResourceNotFoundError('Wallet', $walletNumber);
        }

        return $this->responseSuccess([
            'data' => TransferReceiverResource::make($walletData)
        ]);
    }

    public function getReceiverHistory(Request $request)
    {
        $transferHistory = me()->wallet->transactions()
            ->where('transaction_type', TransactionType::TRANSFER)
            ->get();

        $walletNumbers = $transferHistory->pluck('metadata.wallet_number')->unique();

        $receiverWallets = Wallet::whereIn('wallet_number', $walletNumbers->toArray())->with('user')->get();

        return $this->responseSuccess([
            'data' => $receiverWallets->map(function($walletItem) {
                return TransferReceiverResource::make($walletItem);
            })
        ]);
    }

    public function makeTransfer(Request $request)
    {
        $request->validate([
            'amount' => ['required', 'numeric', XRule::join('min', config('wallet.transfer.min_amount')), XRule::join('max', config('wallet.transfer.max_amount'))],
            'wallet_number' => ['required', 'string', 'max:255'],
            'message' => ['nullable', 'string', 'max:140']
        ]);

        $walletNumber = $request->get('wallet_number');
        $transferAmount = $request->get('amount');
        $walletData = Wallet::excludeSelf()->whereWalletNumber($walletNumber)->with('user')->first();

        if($walletData) {
            try {
                $amountCents = (int) round((float) $transferAmount * 100);
                $netAmountCents = app(WalletPostingService::class)->transfer(
                    me(),
                    $walletData,
                    $amountCents,
                    (float) config('wallet.commission.transfer'),
                    $request->header('Idempotency-Key'),
                    $request->get('message'),
                );
                if ($netAmountCents instanceof \App\Services\Wallet\PendingWalletDebit) {
                    return response()->json(['data' => ['status' => 'pending'], 'message' => __('virtual_cards.debit_pending')], 202);
                }
                if ($netAmountCents !== null) {
                    $walletData->user->notify(new PaymentReceivedNotification(Num::currency($netAmountCents / 100, me()->wallet->currency)));
                }

                return $this->responseSuccess(['data' => null]);
            } catch (ValidationException $exception) {
                $errors = $exception->errors();
                $amountError = $errors['formData.amount'][0] ?? $errors['amount'][0] ?? null;
                $message = $amountError
                    ?? $errors['Idempotency-Key'][0]
                    ?? __('wallet.validation.transfer.amount.can_afford');

                return $this->responseValidationError([
                    'message' => $message,
                    'errors' => $amountError ? ['amount' => [$amountError]] : $errors,
                ]);
            }
        }
        else {
            return $this->responseResourceNotFoundError('Wallet', $walletNumber);
        }
    }

    private function getActiveProviders()
    {
        $paymentProviders = config('payment.providers', []);

        $providers = collect($paymentProviders)->filter(function($provider) {
            if (($provider['driver'] ?? null) === 'nowpayments' && me()->wallet?->currency !== 'USD') return false;
            if (($provider['driver'] ?? null) === 'binance' && app()->environment('staging')) return false;

            return ! empty($provider['status']) && ! empty($provider['driver'])
                && ($provider['driver'] !== 'binance' || \App\Services\Payment\Binance\BinanceDepositService::configured($provider));
        })->mapWithKeys(function($provider) {
            return [$provider['driver'] => $provider];
        });

        return $providers;
    }

    private function missingProviderCredentials(array $providerData): array
    {
        $credentials = $providerData['credentials'] ?? [];

        $requiredCredentials = match ($providerData['driver'] ?? '') {
            'stripe' => ['secret_key'],
            'paypal' => ['client_id', 'secret_key'],
            'yoo_kassa', 'yookassa' => ['shop_id', 'secret_key'],
            'robokassa' => ['merchant_login', 'pass_one', 'pass_two'],
            default => []
        };

        return array_values(array_filter($requiredCredentials, function($credentialName) use ($credentials) {
            return empty($credentials[$credentialName]);
        }));
    }
}
