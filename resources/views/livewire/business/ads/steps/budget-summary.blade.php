<aside class="ad-budget-summary" aria-label="Budget summary" x-data="adBudgetSummary(@js($fixedRateCents), @js($adData->status->value === 'draft' || !$adData->funding_metadata))"
    data-budget-balance="{{ $budgetBalance['raw'] }}" data-budget-usd="{{ $budgetBalance['usd'] ? 'true' : 'false' }}"
    data-budget-history="{{ json_encode($dailyViewHistory) }}">
    <h3>Budget summary</h3>
    @if($previewData)
        @php($previewPhoto = $previewData['media_type'] === 'image' ? $previewData['media_url'] : $previewData['thumbnail_url'])
        <div class="ad-budget-creative" x-show="visibleStep === 4">
            @if($previewPhoto)<img src="{{ $previewPhoto }}" alt="" width="48" height="48">@endif
            <div><p>{{ $previewData['headline'] }}</p><p class="ad-help">Placement preview available in Review</p></div>
        </div>
    @endif
    <dl>
        <div><dt>Daily budget</dt><dd x-text="money(daily)"></dd></div>
        <div><dt>Duration</dt><dd x-text="days ? days + (days === 1 ? ' day' : ' days') : '—'"></dd></div>
        <div><dt>Maximum total</dt><dd x-text="money(total)"></dd></div>
        <div><dt>Available ad balance</dt><dd>{{ $budgetBalance['formatted'] }}</dd></div>
        <div><dt>Daily qualified view capacity</dt><dd x-text="number(capacity)"></dd></div>
        <div><dt>Estimated daily qualified views</dt><dd x-text="estimate"></dd></div>
        <div><dt>Placements</dt><dd x-text="placements"></dd></div>
    </dl>
    <p class="ad-help" x-show="!estimateAvailable">Actual views depend on eligible traffic. A range appears when matching campaigns have enough history.</p>
    <p class="ad-help">You’re charged for qualified views. Button clicks don’t add a charge.</p>
    <p class="ad-help" x-show="needsFunding && usd && total > balance">Add ad funds before delivery. You can still submit for review.</p>
    <p class="ad-help" x-show="!usd">A USD ad wallet is required for delivery.</p>
</aside>
