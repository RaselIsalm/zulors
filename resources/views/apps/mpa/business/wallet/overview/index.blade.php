@extends('businessLayout::index')

@section('pageContent')
    <x-page-title titleText="{{ __('business/wallet.index_title') }}"></x-page-title>
    @livewire('business.wallet.overview')

    <div class="mt-10 pb-28 lg:mt-6 lg:pb-0">
        @include('business::wallet.overview.parts.cashouts-table', [
            'cashouts' => $cashouts
        ])
    </div>
@endsection
