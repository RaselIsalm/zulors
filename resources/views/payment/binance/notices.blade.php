@extends('adminLayout::index')

@section('pageContent')
    <x-page-title :titleText="__('binance.inbox_title')" />
    <div class="mb-4 flex flex-wrap gap-4 text-par-m">
        @foreach(['processing', 'under_review', 'credited', 'rejected'] as $state)
            <span>{{ __('binance.'.$state) }} <strong>{{ $counts[$state] ?? 0 }}</strong></span>
        @endforeach
    </div>
    <p class="mb-4 text-par-m">{{ __('binance.inbox_help') }}</p>
    <form class="mb-4 flex flex-wrap gap-2" method="get" action="{{ route('admin.payments.index') }}">
        <label>
            <span>{{ __('binance.order_reference') }}</span>
            <input class="rounded-lg border border-bord-pr px-2 py-1" required name="binance_order" maxlength="36">
        </label>
        <button class="rounded-lg border border-bord-pr px-3" type="submit">{{ __('binance.find_order') }}</button>
    </form>
    <x-table.table>
        <x-table.thead>
            <x-table.th>{{ __('binance.amount') }}</x-table.th>
            <x-table.th>{{ __('binance.binance_time') }}</x-table.th>
            <x-table.th>{{ __('binance.detected_time') }}</x-table.th>
            <x-table.th>{{ __('binance.status') }}</x-table.th>
        </x-table.thead>
        <x-table.tbody>
            @forelse($notices as $notice)
                <tr>
                    <td class="p-3">{{ $notice->amount }} USDT</td>
                    <td class="p-3">{{ $notice->reported_at->utc()->format('Y-m-d H:i:s') }} UTC</td>
                    <td class="p-3">{{ $notice->detected_at->utc()->format('Y-m-d H:i:s') }} UTC</td>
                    <td class="p-3">
                        @if($notice->verified_payment_id)
                            <a class="underline" href="{{ route('admin.payments.show', $notice->verified_payment_id) }}">{{ __('binance.linked_order') }}</a>
                        @else
                            <a class="underline" href="{{ route('admin.binance.candidates', $notice->id) }}">{{ __($notice->detected_at->addMinutes(5)->isPast() ? 'binance.needs_review' : 'binance.find_candidates') }}</a>
                        @endif
                    </td>
                </tr>
            @empty
                <x-table.empty colspan="4" />
            @endforelse
        </x-table.tbody>
    </x-table.table>
    {{ $notices->links('pagination.index') }}
@endsection
