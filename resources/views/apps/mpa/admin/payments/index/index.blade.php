@extends('adminLayout::index')

@section('pageContent')
    <x-page-title titleText=" {{ __('admin/payments.index_title') }}"></x-page-title>

    @if(\App\Settings\Acquiring\NowPaymentsSettings::available())
        <form method="GET" class="mb-4 flex flex-wrap items-center gap-2 text-par-s text-lab-pr">
            <input class="h-11 flex-1 rounded-xl bg-input-pr px-3" name="np_search" maxlength="192"
                aria-label="Search NOWPayments" placeholder="Order, invoice, payment ID or TXID" value="{{ request('np_search') }}">
            <select name="np_status" class="h-11 rounded-xl bg-input-pr px-3" aria-label="NOWPayments status">
                @foreach(['all','pending','completed','failed','cancelled','expired','needs_review','underpaid','overpaid','wrong_asset','multiple_payments','refunded'] as $key)
                    <option value="{{ $key }}" @selected(request('np_status') === $key)>{{ $key === 'all' ? 'All NOWPayments' : ucfirst(str_replace('_',' ',$key)) }}</option>
                @endforeach
            </select>
            <x-ui.buttons.pill size="sm" type="submit" btnText="Search" />
            <a href="{{ route('admin.payments.index') }}" class="underline">Reset</a>
        </form>
    @endif
    @if(config('binance.mail_checkout'))
        <a class="mb-4 inline-block underline" href="{{ route('admin.binance.notices') }}">{{ __('binance.inbox_title') }}</a>
    @endif

	<x-table.table>
		<x-table.thead>
			<x-table.th>{{ __('table.labels.user') }}</x-table.th>
			<x-table.th>{{ __('table.labels.amount') }}</x-table.th>
			<x-table.th>{{ __('table.labels.type') }}</x-table.th>
			<x-table.th>{{ __('table.labels.method') }}</x-table.th>
			<x-table.th>{{ __('table.labels.status') }}</x-table.th>
			<x-table.th>{{ __('table.labels.created_at') }}</x-table.th>
			<x-table.th>#ID</x-table.th>
			<x-table.th>{{ __('labels.table.actions') }}</x-table.th>
		</x-table.thead>
		<x-table.tbody>
			@if($payments->isNotEmpty())
				@foreach ($payments as $paymentData)
					@include('admin::payments.index.parts.payment-item', [
						'paymentData' => $paymentData
					])
				@endforeach
			@else
				<x-table.empty colspan="9"></x-table.empty>
			@endif
		</x-table.tbody>
	</x-table.table>

	@unless($payments->isEmpty())
		<div class="mt-4">
			{{ $payments->onEachSide(1)->withQueryString()->links('pagination.index') }}
		</div>
	@endunless
@endsection
