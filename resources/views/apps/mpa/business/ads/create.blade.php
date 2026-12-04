@extends('businessLayout::index')

@section('pageContent')
    <div class="business-ad-page">
        <h1 class="ad-page-title">{{ __('business/ads.create_title') }}</h1>
        <div class="campaign-entry-actions">
            @include('business::ads.parts.create-draft')
            <a href="{{ route('business.ads.index', ['type' => 'draft']) }}" class="ad-button">{{ __('Saved Drafts') }}</a>
        </div>
    </div>
@endsection
