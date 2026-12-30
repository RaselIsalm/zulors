<?php

namespace App\Services\Payment\NowPayments;

use Brick\Math\BigDecimal;
use JsonException;
use UnexpectedValueException;

final class NowPaymentsAmounts
{
    // Preserve numeric tokens verbatim for money comparisons after verifying the IPN.
    public static function decode(string $json): array
    {
        try {
            $data = json_decode(preg_replace_callback(
                '/"(?:[^"\\\\]|\\\\.)*"(*SKIP)(*F)|-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?/',
                static fn ($match) => '"'.$match[0].'"', $json
            ), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new UnexpectedValueException('Invalid response');
        }
        if (!is_array($data)) throw new UnexpectedValueException('Invalid response');

        return $data;
    }

    public static function amount(mixed $raw): ?BigDecimal
    {
        if (!is_numeric($raw) || !preg_match('/^\d{1,40}(?:\.\d{1,40})?(?:[eE][+-]?\d{1,2})?$/D', (string) $raw)) return null;

        return BigDecimal::of((string) $raw);
    }

    public static function details(array $payload): array
    {
        $details = [];
        foreach (['price_amount','pay_amount','actually_paid','outcome_amount','actually_paid_at_fiat'] as $key) {
            $amount = self::amount($payload[$key] ?? null);
            if ($amount !== null) $details[$key] = (string) $amount;
        }
        foreach (['pay_currency','actually_paid_currency','price_currency','outcome_currency','network','payin_hash','transaction_hash','txid'] as $key) {
            $value = $payload[$key] ?? null;
            if (is_string($value) && preg_match('/^[a-zA-Z0-9_.:-]{1,192}$/D', $value)) $details[$key] = $value;
        }
        $details['txid'] = $details['payin_hash'] ?? $details['transaction_hash'] ?? $details['txid'] ?? null;
        $details['network'] ??= match (strtolower($details['pay_currency'] ?? '')) {
            'usdtbsc', 'bnbbsc', 'usdcbsc' => 'BSC / BEP20',
            'usdttrc20' => 'Tron / TRC20',
            'usdterc20' => 'Ethereum / ERC20',
            'btc' => 'Bitcoin',
            default => null,
        };
        $expected = self::amount($payload['pay_amount'] ?? null);
        $paid = self::amount($payload['actually_paid'] ?? null);
        if ($expected?->isPositive() && $paid !== null) {
            $details['difference'] = (string) $paid->minus($expected);
        }

        return array_filter($details, fn ($v) => $v !== null);
    }
}
