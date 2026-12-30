@extends('adminLayout::index')

@section('pageContent')
    <x-page-title :titleText="__('virtual_cards.all_cards')" />
    <div class="max-w-5xl space-y-6 text-lab-pr">
        @include('admin::config.acquiring.virtual-card-nav')
        @include('admin::config.acquiring.virtual-card-mode-filter')
        <div class="grid gap-3 sm:grid-cols-3">
            <div class="rounded-xl border border-bord-pr bg-bg-pr p-4"><p class="text-lab-sc">{{ __('virtual_cards.total_orders') }}</p><p class="text-2xl font-semibold">{{ $cards->total() }}</p></div>
            <div class="rounded-xl border border-bord-pr bg-bg-pr p-4"><p class="text-lab-sc">{{ __('virtual_cards.status_active') }}</p><p class="text-2xl font-semibold">{{ $totals['active'] ?? 0 }}</p></div>
            <div class="rounded-xl border border-bord-pr bg-bg-pr p-4"><p class="text-lab-sc">{{ __('virtual_cards.status_processing') }}</p><p class="text-2xl font-semibold">{{ ($totals['processing'] ?? 0) + ($totals['pending'] ?? 0) }}</p></div>
        </div>
        <section class="space-y-3 rounded-xl border border-bord-pr bg-bg-pr p-4">
            <h2 class="font-medium">{{ __('virtual_cards.orders') }}</h2>
            @forelse ($cards as $card)
                <a class="block space-y-1 rounded-lg border border-bord-pr p-3 hover:bg-fill-qt" href="{{ route('admin.acquiring.virtual-cards.card', $card) }}">
                    <span class="font-medium">{{ $card->nickname }}</span>
                    <span class="text-lab-sc"> · {{ __('virtual_cards.mode_'.$card->provider_mode) }} · {{ __('virtual_cards.status_'.$card->status) }} · •••• {{ $card->last_four ?? '—' }}</span>
                    <p class="text-par-s text-lab-sc">{{ __('virtual_cards.user_number', ['id' => $card->user_id]) }} · {{ __('virtual_cards.user_card_count', ['count' => $userCardCounts[$card->user_id] ?? 0]) }} · {{ __('virtual_cards.transaction_count', ['count' => $transactionCounts[$card->id] ?? 0]) }} · {{ __('virtual_cards.ordered_at') }}: {{ $card->created_at?->format('Y-m-d H:i') }}</p>
                    @if ($card->issue) <p class="text-par-s">{{ __('virtual_cards.'.$card->issue) }}</p> @endif
                </a>
            @empty
                <p class="text-lab-sc">{{ __('virtual_cards.no_orders') }}</p>
            @endforelse
            {{ $cards->links() }}
        </section>
    </div>
@endsection
