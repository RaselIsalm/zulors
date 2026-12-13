@extends(($editorShell ?? false) ? 'businessLayout::campaign-editor-shell' : 'businessLayout::index')

@section('pageContent')
    <div class="business-ad-page space-y-4">
        <h1 class="ad-page-title">{{ $adData->campaign_label }}</h1>
        @if($lastUpdate?->state === 'submitted')
            <p role="status">{{ __('Update in review') }}</p>
        @elseif($lastUpdate?->state === 'rejected')
            <p role="status">{{ __('Update rejected') }}: {{ $lastUpdate->rejection_reason }}</p>
        @endif
        <form method="POST" action="{{ route('business.ads.revisions.start', $adData) }}">
            @csrf
            <button type="submit" class="ad-button ad-primary">{{ __('Edit campaign') }}</button>
        </form>
        <a href="{{ route('business.ads.show', $adData) }}" class="ad-button">{{ __('Back to campaign') }}</a>
    </div>
@endsection
