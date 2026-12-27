@extends('adminLayout::index')

@section('pageContent')
    <x-page-title titleText="{{ __('admin/creator.title') }}"></x-page-title>

    <x-content>
        @if(session('status'))
            <div class="mb-4 rounded-lg border border-green-700/20 bg-green-700/10 px-4 py-3 text-par-m text-lab-pr">{{ session('status') }}</div>
        @endif
        @if($errors->any())
            <div class="mb-4 rounded-lg border border-red-600/20 bg-red-600/10 px-4 py-3 text-par-m text-lab-pr" role="alert">{{ $errors->first() }}</div>
        @endif

        <div class="mb-8">
            <h2 class="mb-4 text-head-m text-lab-pr">{{ __('admin/creator.program_settings') }}</h2>
            <form method="POST" action="{{ route('admin.creator-monetization.settings') }}" class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                @csrf
                <label class="flex items-center gap-3 rounded-lg border border-bord-pr p-3 text-par-m text-lab-pr">
                    <input type="hidden" name="enabled" value="0">
                    <input type="checkbox" name="enabled" value="1" @checked($settings->enabled)>
                    {{ __('admin/creator.enabled') }}
                </label>
                <label class="block text-par-s text-lab-sc">{{ __('admin/creator.minimum_followers') }}
                    <input class="mt-1 block min-h-10 w-full rounded-lg border border-bord-pr bg-input-pr px-3 text-lab-pr" type="number" name="minimum_followers" min="1" value="{{ $settings->minimum_followers }}" required>
                </label>
                <label class="block text-par-s text-lab-sc">{{ __('admin/creator.monthly_budget') }}
                    <input class="mt-1 block min-h-10 w-full rounded-lg border border-bord-pr bg-input-pr px-3 text-lab-pr" type="number" name="monthly_budget" min="0" step="0.01" value="{{ number_format($settings->monthly_budget_cents / 100, 2, '.', '') }}" required>
                </label>
                <label class="block text-par-s text-lab-sc">{{ __('admin/creator.budget_currency') }}
                    <input class="mt-1 block min-h-10 w-full rounded-lg border border-bord-pr bg-input-pr px-3 uppercase text-lab-pr" type="text" name="currency" maxlength="8" value="{{ $settings->currency }}" required>
                </label>
                <div class="sm:col-span-2 lg:col-span-4">
                    <button class="min-h-10 rounded-lg bg-brand-900 px-4 text-par-m font-medium text-white" type="submit">{{ __('admin/creator.save_settings') }}</button>
                </div>
            </form>
            @if($currentPeriod)
                <p class="mt-3 rounded-lg border border-bord-pr bg-fill-fv px-3 py-2 text-par-s text-lab-pr2">{{ __('admin/creator.budget_locked', ['budget' => number_format($currentPeriod->budget_cents / 100, 2), 'currency' => $currentPeriod->currency]) }}</p>
                <p class="mt-2 text-par-s text-lab-sc">{{ __('admin/creator.budget_effective_next_month', ['budget' => number_format($settings->monthly_budget_cents / 100, 2), 'currency' => strtoupper($settings->currency)]) }}</p>
            @else
                <p class="mt-3 rounded-lg border border-bord-pr bg-fill-fv px-3 py-2 text-par-s text-lab-sc">{{ __('admin/creator.budget_not_locked') }}</p>
            @endif
            <p class="mt-3 text-par-s text-lab-sc">{!! __('admin/creator.settings_note', ['wallet_settings' => '<a class="underline" href="'.route('admin.config.wallet').'">'.__('admin/creator.wallet_settings').'</a>']) !!}</p>
        </div>

        <section class="mt-10">
            <h2 class="mb-4 text-head-m text-lab-pr">Earnings adjustment</h2>
            <form method="POST" action="{{ route('admin.creator-monetization.adjustments') }}" class="grid gap-3 sm:grid-cols-2">
                @csrf
                <input name="creator_id" type="number" min="1" required placeholder="Creator ID" class="min-h-10 rounded-lg border border-bord-pr bg-input-pr px-3 text-par-s text-lab-pr">
                <input name="amount" type="number" step="0.01" required placeholder="Amount (+/-)" class="min-h-10 rounded-lg border border-bord-pr bg-input-pr px-3 text-par-s text-lab-pr">
                <input name="idempotency_key" required maxlength="140" placeholder="Adjustment key" class="min-h-10 rounded-lg border border-bord-pr bg-input-pr px-3 text-par-s text-lab-pr">
                <input name="reason" required maxlength="4000" placeholder="Reason" class="min-h-10 rounded-lg border border-bord-pr bg-input-pr px-3 text-par-s text-lab-pr">
                <button type="submit" class="min-h-10 rounded-lg bg-brand-900 px-4 text-par-m font-medium text-white sm:col-span-2">Post adjustment</button>
            </form>
        </section>
    </x-content>
@endsection
