@extends('adminLayout::index')

@section('pageContent')
    <x-page-title :titleText="__('virtual_cards.admin_title')" />
    <div class="max-w-4xl space-y-6 text-lab-pr">
        <form class="space-y-4 rounded-xl border border-bord-pr bg-bg-pr p-4" method="post" action="{{ route('admin.acquiring.virtual-cards.update') }}">
            @csrf
            @if (session('virtual_cards_saved'))
                <p role="status">{{ session('virtual_cards_saved') }}</p>
            @endif
            @if ($errors->any())
                <div role="alert" class="rounded-lg border border-bord-pr p-3">
                    @foreach ($errors->all() as $message)
                        <p>{{ $message }}</p>
                    @endforeach
                </div>
            @endif
            <p class="text-lab-sc">{{ __('virtual_cards.sandbox_only') }}</p>
            <label class="flex gap-2">
                <input name="enabled" type="checkbox" value="1" @checked($config['enabled'])>
                {{ __('virtual_cards.enable_orders') }}
            </label>
            <div class="grid gap-4 sm:grid-cols-2">
                @foreach (['fee' => 'fee_cents', 'replacement_fee' => 'replacement_fee_cents', 'limit' => 'limit_cents', 'max_cards' => 'max_cards'] as $input => $field)
                    <label class="block">
                        <span class="mb-1 block">{{ __('virtual_cards.admin_'.$input) }}</span>
                        <input class="w-full rounded-lg border border-bord-pr bg-fill-fv p-2 text-lab-pr"
                            name="{{ $input }}" type="number" step="{{ $input === 'max_cards' ? '1' : '0.01' }}"
                            min="{{ $input === 'max_cards' ? '1' : ($input === 'limit' ? '0.01' : '0') }}"
                            value="{{ $input === 'max_cards' ? $config[$field] : number_format($config[$field] / 100, 2, '.', '') }}" required>
                    </label>
                @endforeach
                <label class="block">
                    <span class="mb-1 block">{{ __('virtual_cards.program') }}</span>
                    <select class="w-full rounded-lg border border-bord-pr bg-fill-fv p-2 text-lab-pr" name="program">
                        <option value="">—</option>
                        @foreach (['COMMERCIAL', 'CONSUMER'] as $program)
                            <option value="{{ $program }}" @selected($config['program'] === $program)>{{ $program }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="block">
                    <span class="mb-1 block">{{ __('virtual_cards.account_id') }}</span>
                    <input class="w-full rounded-lg border border-bord-pr bg-fill-fv p-2 text-lab-pr" name="account_id" value="{{ $config['account_id'] }}">
                </label>
                @foreach (['client_id', 'api_key', 'webhook_secret', 'remote_secret'] as $field)
                    <label class="block">
                        <span class="mb-1 block">{{ __('virtual_cards.'.$field) }}</span>
                        <input class="w-full rounded-lg border border-bord-pr bg-fill-fv p-2 text-lab-pr"
                            name="{{ $field }}" type="password" autocomplete="new-password" placeholder="{{ $saved[$field] ? __('virtual_cards.secret_saved') : '' }}">
                    </label>
                @endforeach
            </div>
            <label class="flex gap-2">
                <input name="on_behalf_of" type="checkbox" value="1" @checked($config['on_behalf_of'])>
                {{ __('virtual_cards.connected_account') }}
            </label>
            <dl class="space-y-2 text-par-s text-lab-sc">
                <div><dt>{{ __('virtual_cards.webhook_url') }}</dt><dd class="break-all">{{ route('airwallex.webhook') }}</dd></div>
                <div><dt>{{ __('virtual_cards.remote_url') }}</dt><dd class="break-all">{{ route('airwallex.remote-authorization') }}</dd></div>
            </dl>
            <button class="rounded-lg border border-bord-pr bg-fill-qt px-4 py-2 text-lab-pr" type="submit">{{ __('virtual_cards.save') }}</button>
        </form>
        <section class="space-y-3 rounded-xl border border-bord-pr bg-bg-pr p-4">
            <h2 class="font-medium">{{ __('virtual_cards.orders') }}</h2>
            @forelse ($cards as $card)
                <div class="space-y-1 border-t border-bord-pr pt-2 text-par-s">
                    <p>{{ $card->nickname }} · •••• {{ $card->last_four ?? '—' }} · {{ __('virtual_cards.status_'.$card->status) }} · {{ number_format($card->fee_cents / 100, 2) }} USD</p>
                    <p class="break-all text-lab-sc">#{{ $card->user_id }} · {{ $card->id }} · {{ $card->last_synced_at?->toIso8601String() ?? '—' }}</p>
                    @if ($card->issue)<p>{{ __('virtual_cards.'.$card->issue) }}</p>@endif
                </div>
            @empty
                <p class="text-lab-sc">{{ __('virtual_cards.no_orders') }}</p>
            @endforelse
            {{ $cards->links() }}
        </section>
        <section class="space-y-2 rounded-xl border border-bord-pr bg-bg-pr p-4 text-par-s">
            <h2 class="font-medium">{{ __('virtual_cards.exceptions') }}</h2>
            @forelse ($exceptions as $entry)
                <p class="break-all">{{ $entry->id }} · {{ __('virtual_cards.'.$entry->issue) }} · {{ $entry->updated_at }}</p>
            @empty
                <p class="text-lab-sc">{{ __('virtual_cards.none') }}</p>
            @endforelse
            <h2 class="border-t border-bord-pr pt-3 font-medium">{{ __('virtual_cards.sync_history') }}</h2>
            @forelse ($receipts as $receipt)
                <p class="break-all">{{ $receipt->resource_id }} · {{ $receipt->kind }} · {{ $receipt->processed_at ?? __('virtual_cards.status_processing') }}</p>
            @empty
                <p class="text-lab-sc">{{ __('virtual_cards.none') }}</p>
            @endforelse
        </section>
    </div>
@endsection
