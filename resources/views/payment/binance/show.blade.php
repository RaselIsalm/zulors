@extends('payment.binance.layout')
@section('content')
    <h1>{{ __('binance.title', ['coin' => $deposit->coin]) }}</h1>
    @if($deposit->coin === 'USDT' && $deposit->usd_rate === '1')<p class="muted">{{ __('binance.fixed_policy') }}</p>@endif
    <p class="notice alert">{{ __('binance.network_notice', ['coin' => $deposit->coin]) }}</p>
    <section class="card">
        <span class="label">{{ __('binance.send_amount') }}</span>
        <div class="amount">{{ $deposit->crypto_amount }} <small>{{ $deposit->coin }}</small></div>
        <p class="muted">{{ __('binance.wallet_credit') }}: <strong>{{ $payment->formatted_amount }}</strong></p>
        @if($deposit->display_state === 'awaiting_payment')
        <div class="qr">
            <canvas data-deposit-qr data-address="{{ $deposit->address }}" aria-label="{{ __('binance.address') }}"></canvas>
            <p data-qr-error hidden role="alert">{{ __('binance.qr_failed') }}</p>
        </div>
        @endif
        <span class="label">{{ __('binance.address') }}</span>
        <span class="address">{{ $deposit->address }}</span>
        @if($deposit->display_state === 'awaiting_payment')
        <div class="actions">
            <button type="button" data-copy-address data-address="{{ $deposit->address }}" data-success="{{ __('binance.copied') }}" data-failure="{{ __('binance.copy_failed') }}">{{ __('binance.copy') }}</button>
            <button type="button" class="secondary" data-save-qr hidden>{{ __('binance.save_qr') }}</button>
        </div>
        <div class="muted sr-status" data-copy-feedback role="status" aria-live="polite"></div>
        @endif
    </section>
    <section class="card">
        <h2>{{ __('binance.payment_details') }}</h2>
        <div class="row"><span class="muted">{{ __('binance.order') }}</span><span>#{{ $payment->id }}</span></div>
        <div class="row"><span class="muted">{{ __('binance.status') }}</span><span class="status" @if($deposit->state === 'under_review') data-under-review @endif>{{ __('binance.'.$deposit->display_state) }}</span></div>
        <div class="row"><span class="muted">{{ __('binance.fixed_network') }}</span><span>BSC (BEP20)</span></div>
        <div class="row"><span class="muted">{{ __('binance.rate') }}</span><span>1 {{ $deposit->coin }} = {{ $deposit->usd_rate }} USD</span></div>
        <div class="row"><span class="muted">{{ __('binance.expires') }}</span><span>{{ $deposit->quote_expires_at->format('d M Y, H:i T') }}</span></div>
        @if($deposit->transaction_hash)<p class="label">{{ __('binance.transaction') }}</p><span class="address">{{ $deposit->transaction_hash }}</span>@endif
    </section>
    @if($deposit->display_state === 'quote_expired')<p class="notice alert">{{ __('binance.expired_notice') }}</p>@endif
    @if($deposit->state === 'awaiting_payment')
        <form method="post" action="{{ route('binance.deposits.submit', $payment->payment_uuid) }}" class="card">
            @csrf
            <label for="transaction-hash">{{ __('binance.transaction') }}</label>
            <input id="transaction-hash" name="transaction_hash" value="{{ old('transaction_hash') }}" required pattern="0x[0-9a-fA-F]{64}" maxlength="66" placeholder="0x…" autocomplete="off" spellcheck="false" aria-describedby="tx-help">
            <p id="tx-help" class="muted">{{ __('binance.tx_help') }}</p>
            <button class="wide" type="submit">{{ __('binance.submit') }}</button>
        </form>
    @endif
    <p class="muted">{{ __('binance.review_notice') }}</p>
@endsection
