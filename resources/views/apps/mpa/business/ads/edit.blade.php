@extends('businessLayout::index')

@section('pageContent')
    <div class="business-ad-page">
        <h1 class="ad-page-title">{{ __('business/ads.edit_title') }}</h1>

        @livewire('business.ads.upsert', [
            'adData' => $adData,
            'manual' => true,
            'upsertType' => $adData->status === \App\Enums\Ad\AdStatus::DRAFT ? 'create' : 'edit'
        ])
    </div>
@endsection
