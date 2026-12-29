<?php

namespace App\Services\Payment\Binance;

use App\Models\BinanceMailNotice;
use Brick\Math\BigDecimal;
use DirectoryIterator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

class BinanceMailInbox
{
    // The same scheduler process runs successive sub-minute ticks.
    private array $seen = [];

    public function scan(): void
    {
        $remaining = 32;
        foreach (['new', 'cur'] as $folder) {
            $directory = config('binance.maildir')."/$folder";
            if (! is_readable($directory)) {
                continue;
            }
            foreach (new DirectoryIterator($directory) as $file) {
                if ($file->isLink() || ! $file->isFile() || $file->getSize() > 524288
                    || $file->getMTime() < time() - 172800) {
                    continue;
                }

                $id = explode(':', $file->getFilename(), 2)[0];
                $key = hash('sha256', $id.':'.$file->getSize().':'.$file->getMTime());
                if (isset($this->seen[$key]) || Cache::has('binance:mail:'.$key)) {
                    $this->seen[$key] = true;
                    continue;
                }
                // A concurrent move from new to cur is retried on the next scan.
                $raw = @file_get_contents($file->getPathname(), length: 524289);
                if ($raw === false || strlen($raw) > 524288) {
                    continue;
                }
                $this->record($raw);
                Cache::put('binance:mail:'.$key, true, now()->addDays(3));
                $this->seen[$key] = true;
                if (--$remaining === 0) {
                    return;
                }
            }
        }
    }

    public function record(string $raw): bool
    {
        [$headers, $body] = array_pad(explode("\n\n", str_replace("\r\n", "\n", $raw), 2), 2, '');
        $headers = preg_replace('/\n[\t ]+/', ' ', $headers);
        if (! preg_match('/^From:[ \t]*(?:[^<>\n]*<do-not-reply@ses\.binance\.com>|do-not-reply@ses\.binance\.com)[ \t]*$/mi', $headers)
            || ! preg_match('/^Subject:[ \t]*(.+)$/mi', $headers, $subject)) {
            return false;
        }

        $title = iconv_mime_decode(trim($subject[1]), ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
        if (! $title || ! preg_match('/^\[Binance\] USDT Deposit Confirmed - (\d{4}-\d\d-\d\d \d\d:\d\d:\d\d) \(UTC\)(?: - \d{4}-\d\d-\d\d \d\d:\d\d:\d\d \(UTC\))?$/D', $title, $date)) {
            return false;
        }

        if (preg_match('/^Content-Transfer-Encoding: base64\s*$/mi', $headers)) {
            $body = base64_decode($body, true) ?: '';
        } elseif (preg_match('/^Content-Transfer-Encoding: quoted-printable\s*$/mi', $headers)) {
            $body = quoted_printable_decode($body);
        }

        $body = preg_replace('/\s+/u', ' ', trim(html_entity_decode(preg_replace('/<[^>]*>/', ' ', $body), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if (! $body || ! preg_match('/\bUSDT Deposit Successful\b/i', $body)
            || ! preg_match('/\bdeposit of (\d{1,24}(?:\.\d{1,18})?) USDT is now available\b/i', $body, $amount)) {
            return false;
        }

        $reported = Carbon::createFromFormat('!Y-m-d H:i:s', $date[1], 'UTC');
        if (! $reported || $reported->format('Y-m-d H:i:s') !== $date[1]) {
            return false;
        }

        // Message IDs only deduplicate notification delivery. They never identify a payment.
        preg_match('/^Message-ID:[ \t]*<([^<>\s]+)>[ \t]*$/mi', $headers, $message);
        $fingerprint = hash('sha256', isset($message[1]) ? 'id:'.$message[1] : 'raw:'.str_replace("\r\n", "\n", $raw));
        return BinanceMailNotice::query()->insertOrIgnore([
            'fingerprint' => $fingerprint,
            'amount' => (string) BigDecimal::of($amount[1])->strippedOfTrailingZeros(),
            'reported_at' => $reported->timestamp,
            'detected_at' => now(),
        ]) === 1;
    }
}
