@if (session('virtual_cards_access.mode') === $mode)
    <section class="space-y-2 rounded-xl border border-bord-pr p-4" role="status">
        <h2 class="font-medium">Airwallex · {{ __('virtual_cards.mode_'.$mode) }}</h2>
        <dl>
            @foreach (session('virtual_cards_access.access') as $path => $status)
                <div class="flex flex-wrap justify-between gap-2">
                    <dt>{{ $path === 'balances/current' ? __('virtual_cards.balance_read') : 'GET /issuing/'.$path }}</dt>
                    <dd>{{ __('virtual_cards.access_'.$status) }}</dd>
                </div>
            @endforeach
        </dl>
        @if (session('virtual_cards_access.funding') === 'remote' && is_array(session('virtual_cards_access.remote')))
            <p>Remote Authorization v2 · {{ __('virtual_cards.'.(session('virtual_cards_access.remote')[0] ?? 'access_verified')) }}</p>
        @elseif (session('virtual_cards_access.funding') === 'linked' && session('virtual_cards_access.access.config') === 'verified')
            @forelse (session('virtual_cards_access.issues', []) as $issue)
                <p>{{ __('virtual_cards.'.$issue) }}</p>
            @empty
                <p>{{ __('virtual_cards.issuer_limits_verified') }}</p>
            @endforelse
        @endif
        <p>{{ __('virtual_cards.access_manual') }}</p>
    </section>
@endif
