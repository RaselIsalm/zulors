@php
    $reviewFieldClasses = 'mt-1 block min-h-11 w-full rounded-lg border border-edge-pr bg-input-pr px-3 py-2 text-lab-pr placeholder:text-lab-sc';
    $reviewButtonClasses = 'min-h-11 rounded-lg border border-edge-pr px-4 py-2 font-medium text-lab-pr hover:bg-fill-tr';
@endphp

<section aria-labelledby="binance-review-title" class="mb-8 rounded-xl border border-edge-pr bg-bg-pr p-5 text-par-m text-lab-pr">
    <h2 id="binance-review-title" class="mb-3 font-semibold">{{ __('binance.review_title') }}</h2>
    @if(session('binance_notice'))
        <p role="status" class="mb-3 rounded-lg bg-fill-qt p-3">{{ session('binance_notice') }}</p>
    @endif
    @if($errors->any())
        <div role="alert" class="mb-3 space-y-1 rounded-lg border border-edge-pr bg-fill-qt p-3">
            @foreach($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif
    <dl class="mb-4 space-y-2">
        <div><dt class="text-par-s text-lab-sc">{{ __('binance.order_reference') }}</dt><dd class="break-all">{{ $paymentData->payment_uuid }}</dd></div>
        <div><dt class="text-par-s text-lab-sc">{{ __('table.labels.user') }}</dt><dd>#{{ $paymentData->user_id }}
            @if($paymentData->user)
                <a class="underline" href="{{ route('admin.users.show', $paymentData->user_id) }}">{{ $paymentData->user->name }}</a>
            @endif
        </dd></div>
        @if($binanceDeposit->binance_reference)
            <div><dt class="text-par-s text-lab-sc">{{ __('binance.transfer_reference') }}</dt><dd>{{ $binanceDeposit->binance_reference }}</dd></div>
            <div><dt class="text-par-s text-lab-sc">{{ __('binance.binance_time') }}</dt><dd>{{ $binanceDeposit->binance_paid_at->copy()->utc()->format('Y-m-d H:i:s') }} UTC</dd></div>
        @endif
        <div><dt class="text-par-s text-lab-sc">{{ __('binance.status') }}</dt><dd>{{ __('binance.'.$binanceDeposit->display_state) }}</dd></div>
        <div><dt class="text-par-s text-lab-sc">{{ __('binance.send_amount') }}</dt><dd>{{ $binanceDeposit->crypto_amount }} {{ $binanceDeposit->coin }} · BSC (BEP20)</dd></div>
        <div><dt class="text-par-s text-lab-sc">{{ __('binance.rate') }}</dt><dd>1 {{ $binanceDeposit->coin }} = {{ $binanceDeposit->usd_rate }} USD</dd></div>
        <div><dt class="text-par-s text-lab-sc">{{ __('binance.expires') }}</dt><dd>{{ $binanceDeposit->quote_expires_at->format('d M Y, H:i T') }}</dd></div>
        <div><dt class="text-par-s text-lab-sc">{{ __('binance.address') }}</dt><dd class="break-all">{{ $binanceDeposit->address }}</dd></div>
        <div><dt class="text-par-s text-lab-sc">{{ __('binance.transaction') }}</dt><dd class="break-all">{{ $binanceDeposit->transaction_hash ?: '—' }}</dd></div>
        @if($binanceDeposit->reviewed_at)<div><dt class="text-par-s text-lab-sc">{{ __('binance.reviewed_at') }}</dt><dd>{{ $binanceDeposit->reviewed_at->toIso8601String() }} · #{{ $binanceDeposit->reviewed_by }}</dd></div>@endif
        @if($binanceDeposit->review_note)<div><dt class="text-par-s text-lab-sc">{{ __('binance.review_note') }}</dt><dd>{{ $binanceDeposit->review_note }}</dd></div>@endif
    </dl>
    @if($binanceDeposit->state === 'under_review')
        <p class="mb-4 text-par-m text-lab-sc">{{ __('binance.review_warning') }}</p>
        <form method="post" action="{{ route('admin.binance.review', $binanceDeposit->id) }}">
            @csrf
            <label for="review-note" class="block font-medium">{{ __('binance.review_note') }}</label>
            <textarea id="review-note" name="review_note" required minlength="20" maxlength="2000" class="{{ $reviewFieldClasses }}" rows="4">{{ old('review_note') }}</textarea>
            <label class="my-4 flex items-start gap-2 leading-relaxed">
                <input class="mt-1 size-4 shrink-0" type="checkbox" name="verified_receipt_and_owner" value="1">
                <span>{{ __('binance.attestation') }}</span>
            </label>
            <div class="flex flex-wrap gap-3">
                <button type="submit" name="decision" value="approve" class="{{ $reviewButtonClasses }} bg-fill-qt">{{ __('binance.approve') }}</button>
                <button type="submit" name="decision" value="reject" class="{{ $reviewButtonClasses }}">{{ __('binance.reject') }}</button>
            </div>
        </form>
    @endif
    @if(config('binance.mail_checkout') && $binanceDeposit->coin === 'USDT' && $binanceDeposit->network === 'BSC'
        && !$binanceDeposit->transaction_hash && in_array($binanceDeposit->state, ['awaiting_payment', 'rejected'], true))
        <form method="post" action="{{ route('admin.binance.verify-internal', $binanceDeposit->id) }}" class="grid max-w-lg gap-3">
            @csrf
            @if(request()->integer('binance_notice_id') > 0 || old('notice_id'))
                <input type="hidden" name="notice_id" value="{{ old('notice_id', request()->integer('binance_notice_id')) }}">
            @endif
            <p class="text-lab-sc">{{ __('binance.internal_help') }}</p>
            <label class="block font-medium">{{ __('binance.transfer_reference') }}
                <input name="binance_reference" required maxlength="64" value="{{ old('binance_reference') }}" class="{{ $reviewFieldClasses }}">
            </label>
            <label class="block font-medium">{{ __('binance.verified_amount') }}
                <input name="verified_amount" required inputmode="decimal" value="{{ old('verified_amount') }}" class="{{ $reviewFieldClasses }}">
            </label>
            <label class="block font-medium">{{ __('binance.verified_paid_at') }}
                <input name="verified_paid_at" required maxlength="19" placeholder="2026-12-30 17:26:40" value="{{ old('verified_paid_at') }}" class="{{ $reviewFieldClasses }}">
            </label>
            <label class="block font-medium">{{ __('binance.review_note') }}
                <textarea name="review_note" rows="3" required minlength="20" maxlength="2000" class="{{ $reviewFieldClasses }}">{{ old('review_note') }}</textarea>
            </label>
            <label class="flex items-start gap-2 leading-relaxed">
                <input class="mt-1 size-4 shrink-0" type="checkbox" name="verified_receipt_and_owner" value="1" required>
                <span>{{ __('binance.attestation') }}</span>
            </label>
            <button class="{{ $reviewButtonClasses }} bg-fill-qt" type="submit">{{ __('binance.verify_internal') }}</button>
        </form>
        @if($binanceDeposit->mail_checkout && $binanceDeposit->state === 'awaiting_payment')
            <form method="post" class="mt-4 grid max-w-lg gap-2 border-t border-bord-pr pt-4" action="{{ route('admin.binance.review', $binanceDeposit->id) }}">
                @csrf
                <label class="block font-medium">{{ __('binance.review_note') }}
                    <textarea name="review_note" rows="3" required minlength="20" maxlength="2000" class="{{ $reviewFieldClasses }}"></textarea>
                </label>
                <button class="{{ $reviewButtonClasses }}" name="decision" value="reject" type="submit">{{ __('binance.reject') }}</button>
            </form>
        @endif
    @endif
</section>
