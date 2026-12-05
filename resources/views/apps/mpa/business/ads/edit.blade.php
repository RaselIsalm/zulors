@extends(($editorShell ?? false) ? 'businessLayout::campaign-editor-shell' : 'businessLayout::index')

@section('pageContent')
    <div class="business-ad-page">
        <h1 class="ad-page-title" tabindex="-1">{{ __('business/ads.edit_title') }}</h1>

        @if($adData->approval->isRejected())
            <div class="ad-notice ad-error mb-4" role="alert">
                <p class="font-semibold">{{ __('business/ads.rejected_campaign') }}</p>
                @if(filled($adData->rejection_reason))
                    <p class="mt-1">{{ __('business/ads.review_feedback') }}: {{ $adData->rejection_reason }}</p>
                @endif
            </div>
        @endif

        @livewire('business.ads.upsert', [
            'adData' => $adData,
            'manual' => true,
            'reuseLoadedCampaign' => true,
            'upsertType' => $adData->status === \App\Enums\Ad\AdStatus::DRAFT ? 'create' : 'edit'
        ])
    </div>
@endsection
