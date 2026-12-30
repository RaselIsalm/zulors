@php
    $navMode = in_array($mode ?? null, ['test', 'live'], true) ? $mode : null;
    $links = [
        ['admin.acquiring.virtual-cards.show', 'settings_title'],
        ['admin.acquiring.virtual-cards.ordering', 'advanced'],
        ['admin.acquiring.virtual-cards.cards', 'all_cards'],
        ['admin.acquiring.virtual-cards.exceptions', 'exceptions'],
        ['admin.acquiring.virtual-cards.webhooks', 'sync_history'],
    ];
@endphp
<nav class="flex flex-wrap gap-2" aria-label="{{ __('virtual_cards.admin_title') }}">
    @foreach ($links as [$routeName, $label])
        @php $selected = request()->routeIs($routeName) || ($routeName === 'admin.acquiring.virtual-cards.cards' && request()->routeIs('admin.acquiring.virtual-cards.card')); @endphp
        <a class="rounded-lg border border-bord-pr px-3 py-2 {{ $selected ? 'bg-fill-qt font-medium' : 'text-lab-sc' }}"
            href="{{ route($routeName, $navMode ? ['mode' => $navMode] : []) }}" @if ($selected) aria-current="page" @endif>
            {{ __('virtual_cards.'.$label) }}
        </a>
    @endforeach
</nav>
