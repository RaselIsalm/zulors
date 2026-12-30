@extends('adminLayout::index')

@section('pageContent')
    <x-page-title :titleText="__('virtual_cards.sync_history')" />
    <div class="max-w-5xl space-y-6 text-lab-pr">
        @include('admin::config.acquiring.virtual-card-nav')
        @include('admin::config.acquiring.virtual-card-mode-filter')
        <section class="space-y-3 rounded-xl border border-bord-pr bg-bg-pr p-4">
            <h2 class="font-medium">{{ __('virtual_cards.sync_history') }} ({{ $receipts->total() }})</h2>
            @forelse ($receipts as $receipt)
                <div class="border-t border-bord-pr pt-3">
                    <p class="font-medium">{{ $receipt->kind }} · {{ $receipt->result ?? __('virtual_cards.status_processing') }}</p>
                    <p class="break-all text-par-s text-lab-sc">{{ $receipt->resource_id }} · {{ $receipt->created_at }} · {{ $receipt->processed_at ?? '—' }}</p>
                </div>
            @empty
                <p class="text-lab-sc">{{ __('virtual_cards.none') }}</p>
            @endforelse
            {{ $receipts->links() }}
        </section>
    </div>
@endsection
