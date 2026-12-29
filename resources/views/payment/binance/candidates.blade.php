@extends('adminLayout::index')

@section('pageContent')
    <x-page-title :titleText="__('binance.find_candidates')" />
    <p class="mb-4">{{ $notice->amount }} USDT · {{ $notice->reported_at->utc()->format('Y-m-d H:i:s') }} UTC</p>
    <p class="mb-4">{{ __('binance.inbox_help') }}</p>
    @if($verifiedPaymentId)
        <a class="underline" href="{{ route('admin.payments.show', $verifiedPaymentId) }}">{{ __('binance.linked_order') }}</a>
    @else
        <x-table.table>
            <x-table.thead>
                <x-table.th>{{ __('table.labels.user') }}</x-table.th>
                <x-table.th>{{ __('binance.order_reference') }}</x-table.th>
                <x-table.th>{{ __('binance.amount') }}</x-table.th>
                <x-table.th>{{ __('binance.date') }} (UTC)</x-table.th>
                <x-table.th>{{ __('binance.status') }}</x-table.th>
            </x-table.thead>
            <x-table.tbody>
                @forelse($orders as $order)
                    <tr>
                        <td class="p-3">
                            @if($order->payment->user)
                                <a class="underline" href="{{ route('admin.users.show', $order->payment->user_id) }}">{{ $order->payment->user->name }}</a>
                            @endif
                            <span>#{{ $order->payment->user_id }}</span>
                        </td>
                        <td class="p-3"><a class="underline" href="{{ route('admin.payments.show', ['paymentId' => $order->payment_id, 'binance_notice_id' => $notice->id]) }}">{{ $order->payment->payment_uuid }}</a></td>
                        <td class="p-3">{{ $order->crypto_amount }} USDT</td>
                        <td class="p-3">{{ $order->created_at->copy()->utc()->format('Y-m-d H:i:s') }}</td>
                        <td class="p-3">{{ __('binance.'.$order->display_state) }}</td>
                    </tr>
                @empty
                    <x-table.empty colspan="5" />
                @endforelse
            </x-table.tbody>
        </x-table.table>
        {{ $orders->links('pagination.index') }}
    @endif
@endsection
