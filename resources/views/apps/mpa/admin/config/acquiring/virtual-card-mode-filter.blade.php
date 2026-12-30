<nav class="flex flex-wrap gap-2" aria-label="{{ __('virtual_cards.provider_mode') }}">
    @foreach (['all', 'live', 'test'] as $option)
        <a class="rounded-lg border border-bord-pr px-3 py-1.5 {{ $option === $mode ? 'bg-fill-qt font-medium' : 'text-lab-sc' }}"
            href="{{ route(request()->route()->getName(), ['mode' => $option]) }}" @if ($option === $mode) aria-current="page" @endif>
            {{ __('virtual_cards.mode_'.$option) }}
        </a>
    @endforeach
</nav>
