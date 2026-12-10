@extends('businessLayout::index')

@section('pageContent')
    <main class="space-y-5">
        <x-entity.title :title="__('Leads')" :caption-title="$adData->campaign_label" />
        @if(session('campaign-action'))
            <p class="ad-notice" role="status">{{ session('campaign-action') }}</p>
        @endif
        <div class="flex flex-wrap gap-3">
            <a class="ad-button" href="{{ route('business.ads.show', $adData) }}">{{ __('Back to campaign') }}</a>
            <a class="ad-button ad-primary" href="{{ route('business.ads.leads', ['adId' => $adData->id, 'format' => 'csv']) }}">{{ __('Export CSV') }}</a>
            @if($leads->total())
                <form method="POST" action="{{ route('business.ads.leads.delete', $adData) }}" onsubmit="return confirm(@js(__('Delete all contact details collected by this campaign? Aggregate campaign reporting will remain.')))" >
                    @csrf
                    <button class="ad-button" type="submit">{{ __('Delete lead details') }}</button>
                </form>
            @endif
        </div>
        <p class="ad-help">{{ __('Lead contact details are encrypted in storage and visible here only to the campaign owner. Campaign result counts remain after deleting these details.') }}</p>
        <section class="overflow-hidden rounded-2xl border border-bord-pr bg-fill-fv" aria-label="{{ __('Lead submissions') }}">
            @if($leads->count())
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[42rem] text-left">
                        <thead class="border-b border-bord-pr text-lab-sc">
                            <tr><th class="p-4">{{ __('Name') }}</th><th class="p-4">{{ __('auth.email') }}</th><th class="p-4">{{ __('Phone') }}</th><th class="p-4">{{ __('Submitted') }}</th></tr>
                        </thead>
                        <tbody>
                            @foreach($leads as $lead)
                                <tr class="border-b border-bord-pr last:border-0">
                                    <td class="p-4 text-lab-pr2">{{ $lead->name }}</td>
                                    <td class="p-4 text-lab-pr2"><a class="underline" href="mailto:{{ $lead->email }}">{{ $lead->email }}</a></td>
                                    <td class="p-4 text-lab-pr2">{{ $lead->phone ?: '—' }}</td>
                                    <td class="p-4 text-lab-sc">{{ $lead->created_at?->format('Y-m-d H:i') }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="p-4">{{ $leads->links() }}</div>
            @else
                <p class="p-8 text-center text-lab-sc">{{ __('No leads have been submitted yet.') }}</p>
            @endif
        </section>
    </main>
@endsection
