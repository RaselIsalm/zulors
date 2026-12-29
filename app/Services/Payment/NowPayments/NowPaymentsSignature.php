<?php

namespace App\Services\Payment\NowPayments;

use stdClass;

class NowPaymentsSignature
{
    public static function matches(stdClass $payload, string $secret, string $signature): bool
    {
        $body = json_encode(self::sortKeys($payload), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR);

        // PHP and JavaScript spell small exponent-form numbers differently.
        $body = preg_replace_callback('/"(?:[^"\\\\]|\\\\.)*"(*SKIP)(*F)|(-?)(\d)(?:\.(\d+))?e([+-]?\d+)/i', static function (array $match): string {
            [, $sign, $whole, $fraction, $exponent] = $match;
            $exponent = (int) $exponent;
            $digits = $whole.rtrim($fraction, '0');
            if ($exponent < -6 || $exponent >= 21) {
                return $sign.$digits[0].(strlen($digits) > 1 ? '.'.substr($digits, 1) : '').'e'.($exponent >= 0 ? '+' : '').$exponent;
            }

            $point = 1 + $exponent;
            if ($point <= 0) {
                return $sign.'0.'.str_repeat('0', -$point).$digits;
            }

            return $point >= strlen($digits)
                ? $sign.str_pad($digits, $point, '0')
                : $sign.substr($digits, 0, $point).'.'.substr($digits, $point);
        }, $body);

        return hash_equals(hash_hmac('sha512', $body, $secret), $signature);
    }

    private static function sortKeys(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::sortKeys(...), $value);
        }

        if ($value instanceof stdClass) {
            $keys = (array) $value;
            ksort($keys, SORT_STRING);

            return (object) array_map(self::sortKeys(...), $keys);
        }

        return $value;
    }
}
