@extends('adminLayout::index')

@section('pageContent')
    <x-page-title :titleText="__('virtual_cards.card_details')" />
    <div class="max-w-5xl space-y-6 text-lab-pr">
        @include('admin::config.acquiring.virtual-card-nav')
        <a class="inline-block text-lab-sc underline" href="{{ route('admin.acquiring.virtual-cards.cards', ['mode' => $mode]) }}">{{ __('virtual_cards.back_to_cards') }}</a>
        <section class="rounded-xl border border-bord-pr bg-bg-pr p-4">
            <h2 class="text-lg font-medium">{{ $card->nickname }} · •••• {{ $card->last_four ?? '—' }}</h2>
            <dl class="mt-4 grid gap-4 sm:grid-cols-2">
                <div><dt class="text-lab-sc">{{ __('virtual_cards.card_id') }}</dt><dd class="break-all">{{ $card->id }}</dd></div>
                <div><dt class="text-lab-sc">{{ __('virtual_cards.wallet_id') }}</dt><dd>{{ $card->wallet_id }}</dd></div>
                <div><dt class="text-lab-sc">{{ __('virtual_cards.issuer_card_id') }}</dt><dd class="break-all">{{ $card->provider_id ?? '—' }}</dd></div>
                <div><dt class="text-lab-sc">{{ __('virtual_cards.user_id') }}</dt><dd>{{ $card->user_id }}</dd></div>
                <div><dt class="text-lab-sc">{{ __('virtual_cards.provider_mode') }}</dt><dd>{{ __('virtual_cards.mode_'.$mode) }}</dd></div>
                <div><dt class="text-lab-sc">{{ __('virtual_cards.card_status') }}</dt><dd>{{ __('virtual_cards.status_'.$card->status) }}</dd></div>
                <div><dt class="text-lab-sc">{{ __('virtual_cards.holder_status') }}</dt><dd>{{ $holderStatus ?? '—' }}</dd></div>
                <div><dt class="text-lab-sc">{{ __('virtual_cards.ordered_at') }}</dt><dd>{{ $card->created_at?->format('Y-m-d H:i:s') }}</dd></div>
                <div><dt class="text-lab-sc">{{ __('virtual_cards.updated_at') }}</dt><dd>{{ $card->updated_at?->format('Y-m-d H:i:s') }}</dd></div>
                <div><dt class="text-lab-sc">{{ __('virtual_cards.last_synced_at') }}</dt><dd>{{ $card->last_synced_at?->format('Y-m-d H:i:s') ?? '—' }}</dd></div>
                <div><dt class="text-lab-sc">{{ __('virtual_cards.admin_fee') }}</dt><dd>{{ number_format($card->fee_cents / 100, 2) }} USD @if ($feePosting) · #{{ $feePosting }} @endif</dd></div>
                <div><dt class="text-lab-sc">{{ __('virtual_cards.admin_limit') }}</dt><dd>{{ number_format($card->limit_cents / 100, 2) }} USD · {{ $card->interval }}</dd></div>
                <div><dt class="text-lab-sc">{{ __('virtual_cards.funding') }}</dt><dd>{{ __('virtual_cards.funding_'.match (true) {
                    $card->funded_limit_cents === null => 'remote',
                    $card->funded_limit_cents === 0 => 'linked',
                    default => 'reserved',
                }) }}</dd></div>
                @if ($card->funded_limit_cents > 0)
                    <div><dt class="text-lab-sc">{{ __('virtual_cards.budget') }}</dt><dd>{{ number_format($budget / 100, 2) }} USD</dd></div>
                @endif
                @if ($card->issue) <div><dt class="text-lab-sc">{{ __('virtual_cards.exceptions') }}</dt><dd>{{ __('virtual_cards.'.$card->issue) }}</dd></div> @endif
            </dl>
        </section>
        @if ($linkedDebits->isNotEmpty())
            <section class="space-y-3 rounded-xl border border-bord-pr bg-bg-pr p-4">
                <h2 class="font-medium">{{ __('virtual_cards.linked_debits') }}</h2>
                @foreach ($linkedDebits as $debit)
                    <div class="border-t border-bord-pr pt-3">
                        <p>{{ __('virtual_cards.linked_debit_'.$debit->operation) }} · {{ number_format($debit->amount_cents / 100, 2) }} USD · {{ __('virtual_cards.linked_debit_'.$debit->status) }}</p>
                        <p class="text-par-s text-lab-sc">{{ $debit->created_at }} @if ($debit->confirmed_cents !== null) · {{ __('virtual_cards.issuer_remaining', ['amount' => number_format($debit->confirmed_cents / 100, 2)]) }} @endif</p>
                    </div>
                @endforeach
            </section>
        @endif
        @if ($moves->isNotEmpty())
            <section class="space-y-3 rounded-xl border border-bord-pr bg-bg-pr p-4">
                <h2 class="font-medium">{{ __('virtual_cards.moves') }}</h2>
                @foreach ($moves as $move)
                    <div class="break-all border-t border-bord-pr pt-3">
                        {{ $move->created_at }} · {{ $move->from_card === $card->id ? '−' : '+' }}{{ number_format($move->amount_cents / 100, 2) }} USD · {{ $move->phase }}
                        <p>{{ $move->id }} · {{ $move->provider_request_id }}</p>
                    </div>
                @endforeach
            </section>
        @endif
        <section class="space-y-3 rounded-xl border border-bord-pr bg-bg-pr p-4">
            <h2 class="font-medium">{{ __('virtual_cards.activity') }} ({{ $transactions->total() }})</h2>
            @forelse ($transactions as $entry)
                <div class="border-t border-bord-pr pt-3">
                    <p class="font-medium">{{ $entry->merchant ?: '—' }} · {{ __('virtual_cards.tx_'.$entry->status) }} · {{ number_format($entry->amount_cents / 100, 2) }} {{ $entry->currency ?? 'USD' }}</p>
                    <p class="break-all text-par-s text-lab-sc">{{ $entry->id }} · {{ $entry->occurred_at ?? $entry->created_at }}</p>
                    <p class="text-par-s">
                        {{ __('virtual_cards.tx_AUTHORIZED') }} {{ number_format(($entry->held_cents ?? 0) / 100, 2) }} ·
                        {{ __('virtual_cards.posted_debit') }} {{ number_format($entry->debited_cents / 100, 2) }} ·
                        {{ __('virtual_cards.tx_REFUNDED') }} {{ number_format($entry->credited_cents / 100, 2) }} USD
                    </p>
                    @if ($entry->issue) <p class="text-par-s">{{ __('virtual_cards.'.$entry->issue) }}</p> @endif
                </div>
            @empty
                <p class="text-lab-sc">{{ __('virtual_cards.no_activity') }}</p>
            @endforelse
            {{ $transactions->links() }}
        </section>
        <section class="space-y-3 rounded-xl border border-bord-pr bg-bg-pr p-4">
                <h2 class="font-medium">{{ __('virtual_cards.card_sync_history') }} ({{ $receipts->total() }})</h2>
                @forelse ($receipts as $receipt)
                    <p class="break-all border-t border-bord-pr pt-3 text-par-s">{{ $receipt->kind }} · {{ $receipt->created_at }} · {{ $receipt->result ?? __('virtual_cards.status_processing') }} · {{ $receipt->processed_at ?? '—' }}</p>
                @empty
                    <p class="text-lab-sc">{{ __('virtual_cards.none') }}</p>
                @endforelse
                {{ $receipts->links() }}
        </section>
        <section class="space-y-2 rounded-xl border border-bord-pr bg-bg-pr p-4">
            <h2 class="font-medium">{{ __('virtual_cards.security_log') }}</h2>
            @forelse ($audit as $event)
                <p class="break-all border-t border-bord-pr pt-2 text-par-s">
                    {{ $event->created_at }} · {{ $event->action }} · IP #{{ substr($event->network_hash, 0, 10) }} · {{ __('virtual_cards.session') }} #{{ substr($event->session_hash, 0, 10) }}
                </p>
            @empty
                <p class="text-lab-sc">{{ __('virtual_cards.none') }}</p>
            @endforelse
        </section>
    </div>
@endsection
