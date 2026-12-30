<?php

namespace App\Http\Resources\User\Wallet;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Http\Resources\Json\JsonResource;

class TransactionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $binanceTime = $this->metadata['binance_paid_at'] ?? null;
        $binanceReference = $this->metadata['binance_reference'] ?? null;
        $processing = (bool) ($this->metadata['binance_processing'] ?? false);

        return [
            'id' => $this->id,
            'amount' => [
                'raw' => $this->amount,
                'formatted' => $this->formatted_amount
            ],
            'total' => [
                'raw' => $this->amount,
                'formatted' => $this->formatted_amount
            ],
            'tnx_id' => $binanceReference ?? $this->metadata['nowpayments_order_id'] ?? ($this->id < 0 ? ($this->metadata['checkout_order_id'] ?? $this->metadata['binance_hash'] ?? null) : $this->tnxId),
            'currency' => [
                'name' => $this->currency_name,
                'code' => $this->currency
            ],
            'card_reference' => $this->metadata['issuer_transaction_id'] ?? null,
            'card_last_four' => $this->metadata['last_four'] ?? null,
            'source' => $this->metadata['source'] ?? null,
            'commission' => [
                'rate' => $this->commission,
                'amount' => [
                    'raw' => $this->commission_amount,
                    'formatted' => $this->formatted_commission_amount
                ]
            ],
            'type' => [
                'key' => $this->transaction_type,
                'label' => match ($this->metadata['reason'] ?? null) {
                    'virtual_card_order' => __('virtual_cards.ledger_order'),
                    'virtual_card_activity' => $this->direction->isIncoming()
                        ? __('virtual_cards.ledger_refund') : __('virtual_cards.ledger_purchase'),
                    default => $this->transaction_type->label(),
                }
            ],
            'direction' => $this->direction->value,
            'is_incoming' => $this->direction->isIncoming(),
            'is_internal' => $this->is_internal,
            'status' => [
                'key' => $this->status,
                'label' => isset($this->metadata['nowpayments_detail'])
                    ? __('nowpayments.states.'.$this->metadata['nowpayments_detail'])
                    : ($processing ? __('binance.processing') : $this->status->label()),
                ...(isset($this->metadata['nowpayments_detail']) ? ['detail_key' => $this->metadata['nowpayments_detail']] : [])
            ],
            'date' => [
                'timestamp' => $this->created_at->getTimestamp(),
                'time_ago' => $this->created_at->getTimeAgo(),
                'formatted' => $binanceTime === null ? $this->created_at->getFormatted()
                    : Carbon::createFromTimestampUTC($binanceTime)->format('Y-m-d H:i:s').' UTC'
            ],
            ...($binanceReference ? [
                'binance_order_id' => $this->metadata['binance_order_id'],
                'binance_processing' => $processing,
            ] : []),
            ...(isset($this->metadata['nowpayments_receipt']) ? ['nowpayments' => $this->metadata['nowpayments_receipt']] : []),
            'message' => (isset($this->metadata['message'])) ? $this->metadata['message'] : null
        ];
    }
}
