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

        <h2 class="mb-4 text-head-m text-lab-pr">{{ __('admin/creator.applications') }}</h2>
        <div class="space-y-3">
            @forelse($applications as $application)
                <article class="rounded-xl border border-bord-pr p-4">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <a class="font-medium text-lab-pr hover:underline" href="{{ $application->user->profile_url }}" target="_blank" rel="noreferrer">{{ $application->user->name }}</a>
                            <p class="mt-1 text-par-s text-lab-sc">{{ '@'.$application->user->username }} · {{ __('admin/creator.followers', ['count' => number_format($application->followers_at_application)]) }} · {{ $application->applied_at->format('M j, Y g:i A') }}</p>
                            <p class="mt-1 text-par-s text-lab-pr2">{{ __('admin/creator.status', ['status' => ucfirst($application->status)]) }}@if($application->review_reason) · {{ $application->review_reason }}@endif</p>
                        </div>
                        <form method="POST" action="{{ route('admin.creator-monetization.review', $application) }}" class="flex min-w-64 flex-1 flex-wrap justify-end gap-2 sm:flex-none">
                            @csrf
                            <input class="min-h-10 min-w-48 flex-1 rounded-lg border border-bord-pr bg-input-pr px-3 text-par-s text-lab-pr sm:flex-none" name="review_reason" maxlength="2000" placeholder="{{ __('admin/creator.review_note') }}">
                            <select class="min-h-10 rounded-lg border border-bord-pr bg-input-pr px-3 text-par-s text-lab-pr" name="status" aria-label="{{ __('admin/creator.application_status') }}">
                                <option value="approved">{{ __('admin/creator.approve') }}</option>
                                <option value="rejected">{{ __('admin/creator.reject') }}</option>
                                <option value="suspended">{{ __('admin/creator.suspend') }}</option>
                            </select>
                            <button class="min-h-10 rounded-lg border border-bord-pr bg-fill-qt px-3 text-par-s text-lab-pr" type="submit">{{ __('admin/creator.save') }}</button>
                        </form>
                    </div>
                </article>
            @empty
                <p class="rounded-xl border border-bord-pr p-5 text-par-m text-lab-sc">{{ __('admin/creator.empty') }}</p>
            @endforelse
        </div>
        <div class="mt-4">{{ $applications->links() }}</div>

        <section class="mt-10">
            <h2 class="mb-4 text-head-m text-lab-pr">{{ __('admin/creator.payout_accounts') }}</h2>
            <div class="space-y-3">
                @forelse($payoutAccounts as $payoutAccount)
                    <article class="rounded-xl border border-bord-pr p-4">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div class="min-w-0 flex-1">
                                <a class="font-medium text-lab-pr hover:underline" href="{{ $payoutAccount->user->profile_url }}" target="_blank" rel="noreferrer">{{ $payoutAccount->user->name }}</a>
                                <p class="mt-1 text-par-s text-lab-sc">{{ '@'.$payoutAccount->user->username }} · {{ __('admin/creator.payout_method', ['method' => $payoutAccount->payment_method]) }} · {{ $payoutAccount->submitted_at->format('M j, Y g:i A') }}</p>
                                <pre class="mt-3 whitespace-pre-wrap break-words rounded-lg border border-bord-pr bg-bg-pr p-3 font-sans text-par-m text-lab-pr">{{ $payoutAccount->details }}</pre>
                            </div>
                            <form method="POST" action="{{ route('admin.creator-monetization.payout-accounts.review', $payoutAccount) }}" class="flex min-w-64 flex-1 flex-wrap justify-end gap-2 sm:flex-none">
                                @csrf
                                <input class="min-h-10 min-w-48 flex-1 rounded-lg border border-bord-pr bg-input-pr px-3 text-par-s text-lab-pr sm:flex-none" name="review_reason" maxlength="2000" placeholder="{{ __('admin/creator.review_note') }}">
                                <select class="min-h-10 rounded-lg border border-bord-pr bg-input-pr px-3 text-par-s text-lab-pr" name="status" aria-label="{{ __('admin/creator.payout_accounts') }}">
                                    <option value="verified">{{ __('admin/creator.verify_payout_account') }}</option>
                                    <option value="rejected">{{ __('admin/creator.reject_payout_account') }}</option>
                                </select>
                                <button class="min-h-10 rounded-lg border border-bord-pr bg-fill-qt px-3 text-par-s text-lab-pr" type="submit">{{ __('admin/creator.save') }}</button>
                            </form>
                        </div>
                    </article>
                @empty
                    <p class="rounded-xl border border-bord-pr p-5 text-par-m text-lab-sc">{{ __('admin/creator.payout_accounts_empty') }}</p>
                @endforelse
            </div>
            <div class="mt-4">{{ $payoutAccounts->links() }}</div>
        </section>

        <section class="mt-10">
            <h2 class="mb-4 text-head-m text-lab-pr">Creator appeals</h2>
            <div class="space-y-3">
                @forelse($appeals as $appeal)
                    <article class="rounded-xl border border-bord-pr p-4">
                        <p class="text-par-m text-lab-pr">{{ trim($appeal->first_name.' '.$appeal->last_name) }} · {{ '@'.$appeal->username }} · {{ $appeal->created_at }}</p>
                        <p class="mt-2 text-par-s text-lab-pr2">{{ $appeal->reason }}</p>
                        <form method="POST" action="{{ route('admin.creator-monetization.appeals.review', $appeal->id) }}" class="mt-3 flex flex-wrap gap-2">
                            @csrf
                            <input name="admin_note" required maxlength="4000" placeholder="Review note" class="min-h-10 min-w-64 flex-1 rounded-lg border border-bord-pr bg-input-pr px-3 text-par-s text-lab-pr">
                            <select name="status" class="min-h-10 rounded-lg border border-bord-pr bg-input-pr px-3 text-par-s text-lab-pr"><option value="accepted">Accept</option><option value="rejected">Reject</option></select>
                            <button type="submit" class="min-h-10 rounded-lg border border-bord-pr bg-fill-qt px-3 text-par-s text-lab-pr">Review</button>
                        </form>
                    </article>
                @empty
                    <p class="rounded-xl border border-bord-pr p-5 text-par-m text-lab-sc">No pending creator appeals.</p>
                @endforelse
            </div>
        </section>

        <section class="mt-10">
            <h2 class="mb-4 text-head-m text-lab-pr">Suspicious traffic review</h2>
            <div class="space-y-3">
                @forelse($trafficFlags as $flag)
                    <article class="rounded-xl border border-bord-pr p-4">
                        <p class="text-par-m text-lab-pr">Creator #{{ $flag->creator_id }} · Viewer #{{ $flag->viewer_id }} · {{ $flag->reason_code }} ({{ $flag->event_count }})</p>
                        <form method="POST" action="{{ route('admin.creator-monetization.traffic.review', $flag->id) }}" class="mt-3 flex flex-wrap gap-2">
                            @csrf
                            <input name="reviewer_note" maxlength="2000" placeholder="Reviewer note" class="min-h-10 min-w-64 flex-1 rounded-lg border border-bord-pr bg-input-pr px-3 text-par-s text-lab-pr">
                            <select name="status" class="min-h-10 rounded-lg border border-bord-pr bg-input-pr px-3 text-par-s text-lab-pr"><option value="reviewed">Reviewed</option><option value="confirmed">Confirmed</option><option value="cleared">Cleared</option></select>
                            <button type="submit" class="min-h-10 rounded-lg border border-bord-pr bg-fill-qt px-3 text-par-s text-lab-pr">Save</button>
                        </form>
                    </article>
                @empty
                    <p class="rounded-xl border border-bord-pr p-5 text-par-m text-lab-sc">No open suspicious traffic flags.</p>
                @endforelse
            </div>
        </section>

        <section class="mt-10">
            <h2 class="mb-4 text-head-m text-lab-pr">Earnings adjustment</h2>
            <form method="POST" action="{{ route('admin.creator-monetization.adjustments') }}" class="grid gap-3 sm:grid-cols-2">
                @csrf
                <input name="creator_id" type="number" min="1" required placeholder="Creator ID" class="min-h-10 rounded-lg border border-bord-pr bg-input-pr px-3 text-par-s text-lab-pr">
                <input name="amount" type="number" step="0.01" required placeholder="Amount (+/-)" class="min-h-10 rounded-lg border border-bord-pr bg-input-pr px-3 text-par-s text-lab-pr">
                <input name="idempotency_key" required maxlength="160" placeholder="Adjustment key" class="min-h-10 rounded-lg border border-bord-pr bg-input-pr px-3 text-par-s text-lab-pr">
                <input name="reason" required maxlength="4000" placeholder="Reason" class="min-h-10 rounded-lg border border-bord-pr bg-input-pr px-3 text-par-s text-lab-pr">
                <button type="submit" class="min-h-10 rounded-lg bg-brand-900 px-4 text-par-m font-medium text-white sm:col-span-2">Post adjustment</button>
            </form>
        </section>
    </x-content>
@endsection
