<?php

namespace App\Services\Payment\Binance;

use App\Models\BinanceDeposit;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Http;

class BscReceipt
{
    private const USDT = '0x55d398326f99059ff775485246999027b3197955';
    private const TRANSFER = '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';

    public function verify(BinanceDeposit $order, string $sender, int $boundAt): ?string
    {
        $blockHash = null;
        foreach (['https://bsc-dataseed.binance.org/', 'https://bsc-rpc.publicnode.com'] as $url) {
            if ($this->rpc($url, 'eth_chainId') !== '0x38') return null;
            $receipt = $this->rpc($url, 'eth_getTransactionReceipt', [$order->transaction_hash]);
            if (!is_array($receipt) || !$this->matches($receipt, $order, $sender)) return null;
            $number = $receipt['blockNumber'] ?? '';
            if (!preg_match('/^0x[0-9a-f]{1,12}$/D', $number)) return null;
            $final = $this->rpc($url, 'eth_getBlockByNumber', ['finalized', false]);
            if (hexdec($final['number'] ?? '0') < hexdec($number)) return null;
            $block = $this->rpc($url, 'eth_getBlockByNumber', [$number, false]);
            $time = hexdec($block['timestamp'] ?? '0');
            if ($time <= $boundAt || $time > $order->quote_expires_at->timestamp
                || $time > $order->submitted_at->timestamp + 30
                || ($block['number'] ?? null) !== $number
                || ($block['hash'] ?? null) !== $receipt['blockHash']
                || ($blockHash && $blockHash !== $block['hash'])) return null;
            $blockHash = $block['hash'];
        }
        return $blockHash;
    }

    private function matches(array $receipt, BinanceDeposit $order, string $sender): bool
    {
        if (($receipt['status'] ?? '') !== '0x1' || ($receipt['transactionHash'] ?? '') !== $order->transaction_hash
            || !preg_match('/^0x[a-f0-9]{64}$/D', $receipt['blockHash'] ?? '')
            || strtolower($receipt['from'] ?? '') !== $sender
            || strtolower($receipt['to'] ?? '') !== self::USDT
            || count($receipt['logs'] ?? []) !== 1) return false;

        $log = $receipt['logs'][0];
        $amount = BigDecimal::of($order->crypto_amount)->toScale(18)->getUnscaledValue()->toBase(16);
        return strtolower($log['address'] ?? '') === self::USDT && empty($log['removed'])
            && ($log['topics'] ?? []) === [
                self::TRANSFER, '0x'.str_repeat('0', 24).substr($sender, 2),
                '0x'.str_repeat('0', 24).substr(strtolower($order->address), 2),
            ] && ($log['data'] ?? '') === '0x'.str_pad($amount, 64, '0', STR_PAD_LEFT);
    }

    private function rpc(string $url, string $method, array $params = []): mixed
    {
        return Http::connectTimeout(3)->timeout(6)->withoutRedirecting()
            ->post($url, ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params])
            ->throw()->json('result');
    }
}
