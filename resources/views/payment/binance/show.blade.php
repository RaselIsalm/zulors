@extends('payment.binance.layout')
@section('content')
    @php
        $active = $deposit->display_state === 'awaiting_payment';
        $whatsApp = config('binance.support_whatsapp');
        $support = config('contacts.support_email');
        $supportText = __('binance.support_message', ['order' => $payment->payment_uuid]);
    @endphp
    <section class="divide-y divide-bord-pr rounded-xl border border-bord-pr bg-bg-pr">
        <div class="flex items-center justify-between gap-2 p-3">
            <strong class="amount whitespace-nowrap text-lg font-semibold tabular-nums">{{ $deposit->crypto_amount }} {{ $deposit->coin }}</strong>
            <span class="text-par-s text-lab-sc">{{ $deposit->network }} (BEP20)</span>
        </div>
        @if($deposit->mail_checkout)
            <div class="space-y-1 p-3">
                <p class="text-par-s text-lab-sc">{{ __('binance.order_reference') }}</p>
                <p class="select-all break-all text-par-m">{{ $payment->payment_uuid }}</p>
                @if($active)
                    <p class="text-par-s text-lab-sc" data-time-left></p>
                @endif
            </div>
            <p data-quote-expired role="status" class="p-3 text-par-s" @if($active || $deposit->display_state !== 'quote_expired') hidden @endif>
                {{ __('binance.expired_support') }}
            </p>
            @if($active)
                <div hidden data-checkout-status
                    data-url="{{ route('binance.deposits.status', $payment->payment_uuid) }}"
                    data-wallet="{{ url('/wallet?binance_tracking=1#transactions') }}"
                    data-now="{{ now()->timestamp }}"
                    data-expiry="{{ $deposit->quote_expires_at->timestamp }}"
                    data-support-after="{{ $deposit->created_at->copy()->addMinutes(5)->timestamp }}"
                    data-time-label="{{ __('binance.time_left') }}"></div>
            @endif
        @endif
        @if($active)
            <div data-payment-code class="flex flex-col items-center gap-2 p-3">
                <canvas data-deposit-qr data-address="{{ $deposit->address }}" data-expiry="{{ $deposit->quote_expires_at->getTimestamp() }}" aria-label="{{ __('binance.address') }}" style="width:min(100%, 26svh, 224px);height:auto"></canvas>
                <p data-qr-error hidden role="alert">{{ __('binance.qr_failed') }}</p>
                <button type="button" data-save-qr hidden class="inline-flex min-h-11 items-center gap-2 rounded-lg border border-bord-pr bg-fill-qt px-3 text-par-m">
                    <span class="size-4"><x-ui-icon type="line" name="download-01" /></span>{{ __('binance.save_qr') }}
                </button>
                <div class="flex w-full items-center gap-2">
                    <div class="min-w-0">
                        <p class="text-par-s text-lab-sc">{{ __('binance.address') }}</p>
                        <span class="select-all text-par-m [overflow-wrap:anywhere]">{{ $deposit->address }}</span>
                    </div>
                    <button type="button" aria-label="{{ __('binance.copy') }}" class="grid size-11 shrink-0 place-items-center rounded-lg text-lab-sc hover:bg-fill-qt" data-copy-address data-address="{{ $deposit->address }}" data-success="{{ __('binance.copied') }}" data-failure="{{ __('binance.copy_failed') }}">
                        <span class="size-5"><x-ui-icon name="copy-06" type="line" /></span>
                    </button>
                </div>
                <span data-copy-feedback role="status" class="text-par-s text-lab-sc empty:hidden"></span>
                <p class="text-par-s text-lab-sc">{{ __($deposit->mail_checkout ? 'binance.waiting_notice' : 'binance.owner_check') }}</p>
            </div>
        @elseif($deposit->display_state === 'quote_expired' && !$deposit->mail_checkout)
            <p class="p-3 text-par-s" role="alert">{{ __('binance.expired_notice') }}</p>
        @elseif($deposit->display_state !== 'quote_expired')
            <p class="status p-3" role="status">{{ __('binance.'.$deposit->display_state) }}</p>
        @endif
        @if(!$deposit->mail_checkout && $deposit->state === 'awaiting_payment')
            <form method="post" action="{{ route('binance.deposits.submit', $payment->payment_uuid) }}" class="space-y-2 p-3">
                @csrf
                <label for="transaction-hash" class="block text-par-m">{{ __('binance.transaction') }}</label>
                <input id="transaction-hash" name="transaction_hash" value="{{ old('transaction_hash') }}" required pattern="0x[0-9a-fA-F]{64}" maxlength="66" placeholder="0x…" autocomplete="off" spellcheck="false" aria-describedby="tx-error" class="min-h-11 w-full rounded-lg border border-bord-pr bg-bg-pr px-3 text-base">
                <div id="tx-error" role="alert" class="text-par-s text-red-600">@error('transaction_hash'){{ $message }}@enderror</div>
                <button class="min-h-11 w-full rounded-lg border border-bord-pr bg-fill-qt text-par-m font-medium hover:bg-fill-tr" type="submit">{{ __('binance.paid') }}</button>
            </form>
        @endif
        @if($deposit->mail_checkout)
            <div data-deposit-support class="space-y-1 p-3 text-par-s" @if($active && $deposit->created_at->copy()->addMinutes(5)->isFuture()) hidden @endif>
                <p>{{ __('binance.support_hint') }}</p>
                @if(is_string($whatsApp) && preg_match('/^[1-9][0-9]{6,14}$/D', $whatsApp))
                    <a class="underline" href="https://wa.me/{{ $whatsApp }}?text={{ rawurlencode($supportText) }}" target="_blank" rel="noopener noreferrer">WhatsApp</a>
                @elseif($support)
                    <a class="underline" href="mailto:{{ $support }}?subject={{ rawurlencode($supportText) }}">{{ __('binance.contact_support') }}</a>
                @else
                    <a class="underline" href="{{ url('/help-center') }}">{{ __('binance.contact_support') }}</a>
                @endif
            </div>
        @endif
    </section>
@endsection
