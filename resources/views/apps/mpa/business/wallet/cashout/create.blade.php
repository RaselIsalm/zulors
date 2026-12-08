@extends('businessLayout::index')

@section('pageContent')
    <section class="w-full max-w-lg rounded-2xl border border-bord-pr bg-bg-pr p-4 text-lab-pr sm:p-5" aria-labelledby="withdrawal-title">
        <span class="inline-flex size-11 items-center justify-center rounded-xl border border-bord-pr bg-fill-fv text-lab-pr2" aria-hidden="true">
            <span class="size-6"><x-ui-icon name="credit-card-up" type="line" /></span>
        </span>
        <h1 id="withdrawal-title" class="mb-4 mt-3 text-par-l font-medium">{{ __('business/wallet.withdrawal_title') }}</h1>
        @livewire('business.wallet.request')
    </section>
@endsection
