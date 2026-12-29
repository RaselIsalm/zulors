@extends('payment.binance.layout')
@section('content')
    <h1>{{ __('binance.history') }}</h1>
    <section class="card history">
        @forelse($payments as $payment)
            @php($deposit = $deposits->get($payment->id))
            @if($deposit)
                <a class="row" href="{{ route('binance.deposits.show', $payment->payment_uuid) }}">
                    <span><strong>{{ $payment->formatted_amount }}</strong><br><small class="muted">#{{ $payment->id }} · {{ $payment->created_at->getFormatted() }}</small></span>
                    <span><span class="status">{{ __('binance.'.$deposit->display_state) }}</span><br><small>{{ __('binance.open') }} →</small></span>
                </a>
            @endif
        @empty
            <p class="muted">{{ __('binance.history_empty') }}</p>
        @endforelse
    </section>
    @if($payments->hasPages())
        <nav class="actions" aria-label="{{ __('binance.history') }}">
            @if($payments->previousPageUrl())<a class="button secondary" href="{{ $payments->previousPageUrl() }}">{{ __('pagination.previous') }}</a>@endif
            <span>{{ $payments->currentPage() }} / {{ $payments->lastPage() }}</span>
            @if($payments->nextPageUrl())<a class="button secondary" href="{{ $payments->nextPageUrl() }}">{{ __('pagination.next') }}</a>@endif
        </nav>
    @endif
@endsection
