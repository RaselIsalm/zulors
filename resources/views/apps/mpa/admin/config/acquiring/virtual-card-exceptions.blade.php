@extends('adminLayout::index')

@section('pageContent')
    <x-page-title :titleText="__('virtual_cards.exceptions')" />
    <div class="max-w-5xl space-y-6 text-lab-pr">
        @include('admin::config.acquiring.virtual-card-nav')
        @include('admin::config.acquiring.virtual-card-mode-filter')
        <section class="space-y-3 rounded-xl border border-bord-pr bg-bg-pr p-4">
            <h2 class="font-medium">{{ __('virtual_cards.exceptions') }} ({{ $entries->total() }})</h2>
            @forelse ($entries as $entry)
                <div class="border-t border-bord-pr pt-3">
                    <a class="font-medium underline" href="{{ route('admin.acquiring.virtual-cards.card', $entry->card_id) }}">{{ __('virtual_cards.card_details') }}</a>
                    <p>{{ __('virtual_cards.'.$entry->issue) }}</p>
                    <p class="break-all text-par-s text-lab-sc">{{ $entry->id }} · {{ $entry->updated_at }}</p>
                </div>
            @empty
                <p class="text-lab-sc">{{ __('virtual_cards.none') }}</p>
            @endforelse
            {{ $entries->links() }}
        </section>
    </div>
@endsection
