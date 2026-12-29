<section class="mb-8 rounded-xl border border-edge-pr p-5">
    <h2 class="font-semibold mb-3">{{ __('binance.review_title') }}</h2>
    @if(session('binance_notice'))<p role="status" class="mb-3">{{ session('binance_notice') }}</p>@endif
    @if($errors->any())<div role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
    <dl class="text-par-m space-y-2 mb-4">
        <div><dt>{{ __('binance.order_reference') }}</dt><dd>{{ $paymentData->payment_uuid }}</dd></div>
        <div><dt>{{ __('table.labels.user') }}</dt><dd>#{{ $paymentData->user_id }}
            @if($paymentData->user)
                <a class="underline" href="{{ route('admin.users.show', $paymentData->user_id) }}">{{ $paymentData->user->name }}</a>
            @endif
        </dd></div>
        @if($binanceDeposit->binance_reference)
            <div><dt>{{ __('binance.transfer_reference') }}</dt><dd>{{ $binanceDeposit->binance_reference }}</dd></div>
            <div><dt>{{ __('binance.binance_time') }}</dt><dd>{{ $binanceDeposit->binance_paid_at->copy()->utc()->format('Y-m-d H:i:s') }} UTC</dd></div>
        @endif
        <div><dt>{{ __('binance.status') }}</dt><dd>{{ __('binance.'.$binanceDeposit->display_state) }}</dd></div>
        <div><dt>{{ __('binance.send_amount') }}</dt><dd>{{ $binanceDeposit->crypto_amount }} {{ $binanceDeposit->coin }} · BSC (BEP20)</dd></div>
        <div><dt>{{ __('binance.rate') }}</dt><dd>1 {{ $binanceDeposit->coin }} = {{ $binanceDeposit->usd_rate }} USD</dd></div>
        <div><dt>{{ __('binance.expires') }}</dt><dd>{{ $binanceDeposit->quote_expires_at->format('d M Y, H:i T') }}</dd></div>
        <div><dt>{{ __('binance.address') }}</dt><dd class="break-all">{{ $binanceDeposit->address }}</dd></div>
        <div><dt>{{ __('binance.transaction') }}</dt><dd class="break-all">{{ $binanceDeposit->transaction_hash ?: '—' }}</dd></div>
        @if($binanceDeposit->reviewed_at)<div><dt>{{ __('binance.reviewed_at') }}</dt><dd>{{ $binanceDeposit->reviewed_at->toIso8601String() }} · #{{ $binanceDeposit->reviewed_by }}</dd></div>@endif
        @if($binanceDeposit->review_note)<div><dt>{{ __('binance.review_note') }}</dt><dd>{{ $binanceDeposit->review_note }}</dd></div>@endif
    </dl>
    @if($binanceDeposit->state === 'under_review')
        <p class="mb-4 text-par-m text-lab-sc">{{ __('binance.review_warning') }}</p>
        <form method="post" action="{{ route('admin.binance.review', $binanceDeposit->id) }}">
            @csrf
            <label for="review-note" class="block mb-2">{{ __('binance.review_note') }}</label>
            <textarea id="review-note" name="review_note" required minlength="20" maxlength="2000" class="w-full rounded-lg border p-3 bg-bg-pr text-lab-pr" rows="4">{{ old('review_note') }}</textarea>
            <label class="flex gap-2 my-4"><input type="checkbox" name="verified_receipt_and_owner" value="1"><span>{{ __('binance.attestation') }}</span></label>
            <div class="flex flex-wrap gap-3">
                <button type="submit" name="decision" value="approve" class="rounded-lg border px-4 py-3">{{ __('binance.approve') }}</button>
                <button type="submit" name="decision" value="reject" class="rounded-lg border px-4 py-3">{{ __('binance.reject') }}</button>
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
            <p>{{ __('binance.internal_help') }}</p>
            <label>{{ __('binance.transfer_reference') }}
                <input name="binance_reference" required maxlength="64" value="{{ old('binance_reference') }}" class="block w-full rounded-lg border p-2">
            </label>
            <label>{{ __('binance.verified_amount') }}
                <input name="verified_amount" required inputmode="decimal" value="{{ old('verified_amount') }}" class="block w-full rounded-lg border p-2">
            </label>
            <label>{{ __('binance.verified_paid_at') }}
                <input name="verified_paid_at" required maxlength="19" placeholder="2026-12-30 17:26:40" value="{{ old('verified_paid_at') }}" class="block w-full rounded-lg border p-2">
            </label>
            <label>{{ __('binance.review_note') }}
                <textarea name="review_note" required minlength="20" maxlength="2000" class="block w-full rounded-lg border p-2">{{ old('review_note') }}</textarea>
            </label>
            <label class="flex gap-2"><input type="checkbox" name="verified_receipt_and_owner" value="1" required> {{ __('binance.attestation') }}</label>
            <button class="rounded-lg border px-4 py-3" type="submit">{{ __('binance.verify_internal') }}</button>
        </form>
        @if($binanceDeposit->mail_checkout && $binanceDeposit->state === 'awaiting_payment')
            <form method="post" class="mt-4 grid max-w-lg gap-2 border-t border-bord-pr pt-4" action="{{ route('admin.binance.review', $binanceDeposit->id) }}">
                @csrf
                <label>{{ __('binance.review_note') }}
                    <textarea name="review_note" required minlength="20" maxlength="2000" class="block w-full rounded-lg border p-2"></textarea>
                </label>
                <button class="rounded-lg border px-4 py-3" name="decision" value="reject" type="submit">{{ __('binance.reject') }}</button>
            </form>
        @endif
    @endif
</section>
