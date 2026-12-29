<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

class BinanceMailNotice extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['detected_at' => 'immutable_datetime'];

    protected function reportedAt(): Attribute
    {
        return Attribute::get(fn ($value) => CarbonImmutable::createFromTimestampUTC((int) $value));
    }

    public function candidates(): Builder
    {
        $time = $this->reported_at->setTimezone(config('app.timezone'));

        return BinanceDeposit::query()
            ->where('coin', 'USDT')->where('network', 'BSC')
            ->where('crypto_amount', $this->amount)
            ->where('created_at', '<=', $time)
            ->where('quote_expires_at', '>=', $time)
            ->whereIn('state', ['awaiting_payment', 'under_review', 'processing', 'rejected'])
            ->with('payment.user')
            ->latest('created_at');
    }
}
