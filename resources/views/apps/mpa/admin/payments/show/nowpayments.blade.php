<section class="mb-6 space-y-4 text-par-s text-lab-pr">
    <h2 class="text-par-l font-medium">NOWPayments</h2>
    @if(session('np_result')) <p role="status">{{ session('np_result') }}</p> @endif
    @if($errors->any()) <p role="alert">{{ $errors->first() }}</p> @endif
    @forelse($history['attempts'] as $attempt)
        @php($detail = json_decode($attempt->details, true))
        <div class="rounded-xl border border-bord-pr p-4">
            <strong>{{ $attempt->provider_id }} · {{ $attempt->status }}</strong>
            @if($attempt->review_reason)<p>{{ __('nowpayments.reasons.'.$attempt->review_reason) }}</p>@endif
            <dl class="mt-2 space-y-1">
                @foreach(['network','pay_currency','pay_amount','actually_paid','actually_paid_currency','difference','txid','outcome_currency','outcome_amount'] as $field)
                    @if(isset($detail[$field]))
                        <div class="flex justify-between gap-3">
                            <dt>{{ ucfirst(str_replace('_',' ',$field)) }}</dt>
                            <dd class="min-w-0 break-all text-right tabular-nums">{{ $detail[$field] }}</dd>
                        </div>
                    @endif
                @endforeach
            </dl>
        </div>
    @empty
        <p>No payment attempt verified yet. If the customer has sent funds, check the payment ID before requesting another transfer.</p>
    @endforelse
    <form class="space-y-3" method="POST" action="{{ route('admin.nowpayments.review', $paymentData->id) }}">
        @csrf
        <label class="block">Provider payment ID (optional)
            <input class="block w-full rounded-xl bg-input-pr p-3" name="provider_id" inputmode="numeric" pattern="[0-9]{1,40}" placeholder="Use the saved payment or invoice">
        </label>
        <label class="block">Reason or review note
            <textarea class="block w-full rounded-xl bg-input-pr p-3" required name="reason" minlength="4" maxlength="500"></textarea>
        </label>
        <div class="flex flex-wrap gap-3">
            <button class="rounded-xl bg-brand-900 px-4 py-2 text-white" name="action" value="recheck">Check provider status</button>
            <button class="rounded-xl border border-bord-pr px-4 py-2" name="action" value="note">Save review note</button>
        </div>
        @if(auth()->user()->isRoot() && $paymentData->status->isCompleted() && data_get($paymentData->metadata, 'nowpayments.review_reason') === 'refunded')
            <details>
                <summary>Reconcile full refund</summary>
                <label><input type="checkbox" name="confirm" value="1"> I verified a full refund in NOWPayments. Recover the credited USD amount from the wallet.</label>
                <input type="password" name="current_password" autocomplete="current-password" placeholder="Confirm password" class="block w-full rounded-xl bg-input-pr p-3">
                <button type="submit" name="action" value="refund" class="mt-2 underline">Verify refund and post adjustment</button>
            </details>
        @endif
    </form>
    @foreach($history['reviews'] as $review)
        <p class="break-words">{{ $review->created_at }} · Admin #{{ $review->admin_id }} · {{ $review->action }} {{ $review->provider_id }}<br>{{ $review->reason }}</p>
    @endforeach
    <details>
        <summary>Recent provider events ({{ count($history['events']) }})</summary>
        @foreach($history['events'] as $event)
            <p>{{ $event->created_at }} · {{ $event->event_type }} · {{ $event->status }}</p>
        @endforeach
    </details>
</section>
