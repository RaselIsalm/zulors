<section class="mb-8 rounded-xl border border-edge-pr p-5">
    <h2 class="font-semibold mb-3">{{ __('binance.review_title') }}</h2>
    @if(session('binance_notice'))<p role="status" class="mb-3">{{ session('binance_notice') }}</p>@endif
    @if($errors->any())<div role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
    <dl class="text-par-m space-y-2 mb-4">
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
</section>
