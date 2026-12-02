@extends('businessLayout::index')

@section('pageContent')
    <div class="business-ad-page">
        <h1 class="ad-page-title">{{ __('business/ads.create_title') }}</h1>

        @livewire('business.ads.upsert', [
            'adData' => $adData,
            'upsertType' => 'create'
        ])
    </div>
@endsection
