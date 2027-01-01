@extends('adminLayout::index')

@section('pageContent')
    <x-page-title :titleText="__('virtual_cards.settings_title')" />
    <div class="max-w-4xl space-y-6 text-lab-pr">
        @include('admin::config.acquiring.virtual-card-nav')
        @include('admin::config.acquiring.virtual-card-access')
        <form class="space-y-4 rounded-xl border border-bord-pr bg-bg-pr p-4" method="post" action="{{ route('admin.acquiring.virtual-cards.update') }}">
            @csrf
            @if (session('virtual_cards_saved'))
                <p role="status">{{ session('virtual_cards_saved') }}</p>
            @endif
            @if (session('virtual_cards_setup_hint'))
                <p>{{ session('virtual_cards_setup_hint') }}
                    <a class="underline" href="{{ route('admin.acquiring.virtual-cards.ordering', ['mode' => $mode]) }}">{{ __('virtual_cards.advanced') }}</a>
                </p>
            @endif
            @if ($errors->any())
                <div role="alert" class="rounded-lg border border-bord-pr p-3">
                    @foreach ($errors->all() as $message)
                        <p>{{ $message }}</p>
                    @endforeach
                </div>
            @endif
            <input type="hidden" name="mode" value="{{ $mode }}">
            <nav class="flex flex-wrap items-center gap-2" aria-label="{{ __('virtual_cards.provider_mode') }}">
                @foreach ($modes as $option)
                    <a class="rounded-lg border border-bord-pr px-4 py-2 {{ $option === $mode ? 'bg-fill-qt font-medium' : 'text-lab-sc' }}"
                        href="{{ route('admin.acquiring.virtual-cards.show', ['mode' => $option]) }}"
                        @if ($option === $mode) aria-current="page" @endif>
                        {{ __('virtual_cards.mode_'.$option) }}
                    </a>
                @endforeach
                <span class="text-par-s text-lab-sc">{{ __('virtual_cards.active_mode', ['mode' => __('virtual_cards.mode_'.$activeMode)]) }}</span>
            </nav>
            <p class="text-par-s">{{ __('virtual_cards.scope_help') }}</p>
            <div class="grid gap-4 sm:grid-cols-2">
                @foreach (['client_id', 'api_key', 'login_as', 'webhook_secret', 'created_by', 'limit_currency'] as $field)
                    <label class="block min-w-0">
                        <span class="mb-1 block">{{ __('virtual_cards.'.$field) }}</span>
                        @if ($field === 'limit_currency')
                            <select class="w-full rounded-lg border border-bord-pr bg-fill-fv p-2 text-lab-pr" name="{{ $field }}">
                                <option value="USD">USD</option>
                            </select>
                        @elseif (in_array($field, ['login_as', 'created_by'], true))
                            <input class="w-full rounded-lg border border-bord-pr bg-fill-fv p-2 text-lab-pr"
                                name="{{ $field }}" value="{{ $config[$field] }}" autocomplete="off">
                        @else
                            <input class="w-full rounded-lg border border-bord-pr bg-fill-fv p-2 text-lab-pr"
                                name="{{ $field }}" type="password" autocomplete="new-password" placeholder="{{ $saved[$field] ? __('virtual_cards.secret_saved') : '' }}">
                        @endif
                        @if (in_array($field, ['api_key', 'login_as', 'created_by'], true))
                            <span class="mt-1 block text-par-s text-lab-sc">{{ __('virtual_cards.'.$field.'_help') }}</span>
                        @endif
                    </label>
                @endforeach
            </div>
            <div class="flex flex-wrap gap-2">
                <button class="rounded-lg border border-bord-pr bg-fill-qt px-4 py-2 text-lab-pr" type="submit" name="action" value="save">{{ __('virtual_cards.save') }}</button>
                <button class="rounded-lg border border-bord-pr px-4 py-2 text-lab-pr" type="submit" name="action" value="check">{{ __('virtual_cards.check_connection') }}</button>
                @if ($activeMode !== $mode)
                    <button class="rounded-lg border border-bord-pr px-4 py-2 text-lab-pr" type="submit" name="action" value="activate">{{ __('virtual_cards.save_activate', ['mode' => __('virtual_cards.mode_'.$mode)]) }}</button>
                @endif
            </div>
        </form>
    </div>
@endsection
