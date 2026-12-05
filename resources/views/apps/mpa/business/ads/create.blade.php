@extends(($editorShell ?? false) ? 'businessLayout::campaign-editor-shell' : 'businessLayout::index')

@section('pageContent')
    <div class="business-ad-page">
        <h1 class="ad-page-title" tabindex="-1">{{ __('business/ads.create_title') }}</h1>
        @livewire('business.ads.upsert', ['upsertType' => 'create', 'manual' => true])
    </div>
@endsection
