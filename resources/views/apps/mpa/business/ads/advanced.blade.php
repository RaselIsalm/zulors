@extends('businessLayout::index')

@section('pageContent')
    <div class="business-ad-page">
        <a href="{{ route('business.ads.show', $ad) }}" class="ad-button">{{ __('Back to campaign') }}</a>
        <h1 class="ad-page-title">{{ __('Ad sets and creative tests') }}</h1>
        <p class="ad-help">{{ $ad->campaign_label }} · {{ __('All ad sets share this campaign’s budget.') }}</p>
        @foreach($errors->all() as $error)<p role="alert" class="ad-error">{{ $error }}</p>@endforeach

        <form method="POST" action="{{ route('business.ads.advanced.set.store', $ad) }}" class="ad-review-panel">
            @csrf
            <h2>{{ __('Add ad set') }}</h2>
            <div class="ad-field-grid">
                <label>{{ __('Ad set name') }} <input class="ad-button" name="name" maxlength="120" required></label>
                <label>{{ __('Audience category') }}
                    <select name="category" class="ad-button">
                        <option value="">{{ __('Broad audience') }}</option>
                        @foreach(array_diff_key(__('business/ads.form.target_categories'), ['all' => true]) as $key => $label)
                            <option value="{{ $key }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label>{{ __('Delivery weight') }} <input class="ad-button" type="number" name="weight" value="1" min="1" max="10" required></label>
                <label>{{ __('Starts at (Dhaka time)') }} <input class="ad-button" type="datetime-local" name="starts_at"></label>
                <label>{{ __('Ends at (Dhaka time)') }} <input class="ad-button" type="datetime-local" name="ends_at"></label>
            </div>
            <fieldset>
                <legend>{{ __('Placements') }}</legend>
                @foreach($placements as $placement)
                    <label><input type="checkbox" name="placements[]" value="{{ $placement }}" checked> {{ __('business/ads.form.'.$placement) }}</label>
                @endforeach
            </fieldset>
            <button class="ad-button ad-primary" type="submit">{{ __('Add ad set') }}</button>
        </form>

        @foreach($sets as $set)
            <section class="ad-review-panel my-4">
                <h2>{{ $set->name }}</h2>
                <p>{{ $set->category ? __('business/ads.form.target_categories.'.$set->category) : __('Broad audience') }}
                    · {{ __('Delivery weight') }} {{ $set->weight }}</p>
                <form method="POST" action="{{ route('business.ads.advanced.set.duplicate', [$ad, $set]) }}">
                    @csrf
                    <button class="ad-button" type="submit">{{ __('Duplicate ad set') }}</button>
                </form>
                @unless($ad->isPostSourced() || $ad->promoted_product_id)
                    <details class="my-4">
                        <summary>{{ __('Add creative variant') }}</summary>
                        <form method="POST" action="{{ route('business.ads.advanced.variant.store', [$ad, $set]) }}" class="ad-field-grid">
                            @csrf
                            <label>{{ __('Headline') }} <input class="ad-button" name="headline" maxlength="120" required></label>
                            <label>{{ __('Caption') }} <textarea class="ad-button" name="caption" maxlength="2000" required></textarea></label>
                            <button class="ad-button" type="submit">{{ __('Submit variant for review') }}</button>
                        </form>
                    </details>
                    @php($testAssets = collect($set->is_default ? $ad->placement_flags : $set->placements)
                        ->filter(fn ($placement) => $ad->rotatesPlacementCreative($placement))
                        ->flatMap(fn ($placement) => $ad->placementMedia($placement)->skip(1))->unique('id'))
                    @if($testAssets->isNotEmpty())
                        <details class="my-4">
                            <summary>{{ __('Test another approved asset') }}</summary>
                            <form method="POST" action="{{ route('business.ads.advanced.variant.store', [$ad, $set]) }}" class="ad-field-grid">
                                @csrf
                                <label>{{ __('Asset for variant B') }}
                                    <select class="ad-button" name="creative_asset_id" required>
                                        @foreach($testAssets as $asset)
                                            <option value="{{ $asset->id }}">{{ __('Asset :id', ['id' => $asset->id]) }} · {{ $asset->type->value }}</option>
                                        @endforeach
                                    </select>
                                </label>
                                <button class="ad-button" type="submit">{{ __('Submit variant for review') }}</button>
                            </form>
                        </details>
                    @endif
                @endunless
                @foreach($set->variants as $variant)
                    @php($sample = ($comparisons[$variant->id] ?? collect())->all())
                    <article class="ad-subsection">
                        <h3>{{ $variant->headline }}</h3>
                        @if($variant->creative_asset_id)<p>{{ __('Asset :id', ['id' => $variant->creative_asset_id]) }}</p>@endif
                        <p>{{ $variant->caption }}</p>
                        <p>{{ __(ucfirst($variant->state)) }} @if($variant->rejection_reason) · {{ $variant->rejection_reason }} @endif</p>
                        @if($variant->state === 'approved' && ! $variant->experiment_ended_at)
                            <form method="POST" action="{{ route('business.ads.advanced.experiment', [$ad, $variant]) }}">
                                @csrf
                                <button class="ad-button" name="action" value="{{ $variant->experiment_started_at ? 'stop' : 'start' }}" type="submit">
                                    {{ $variant->experiment_started_at ? __('Stop experiment') : __('Start A/B test') }}
                                </button>
                            </form>
                        @endif
                        @if($variant->experiment_started_at)
                            <dl>
                                @foreach(['A', 'B'] as $arm)
                                    <div><dt>{{ $arm }} · {{ $arm === 'A' ? __('Current ad') : __('Variant') }}</dt>
                                        <dd>{{ number_format($sample[$arm]->views ?? 0) }} {{ __('unique viewers') }}
                                            @if(isset($sample[$arm]->outcomes))
                                                · {{ __(match (\App\Services\Ad\CampaignOutcome::metric($ad)) {
                                                    'reach' => 'Viewable reach',
                                                    'landing_visits' => 'Unique landing visitors',
                                                    'first_messages' => 'Unique first-message senders',
                                                    default => 'Unique CTA clickers',
                                                }) }} {{ number_format($sample[$arm]->outcomes) }}
                                            @endif
                                            @if(!empty($sample[$arm]->outcomes) && $sample[$arm]->spent_cents !== null)
                                                · {{ __('Cost per result') }} {{ \App\Support\Num::currency($sample[$arm]->spent_cents / 100 / $sample[$arm]->outcomes) }}
                                            @endif
                                        </dd></div>
                                @endforeach
                            </dl>
                            <p>{{ $variant->experiment_ended_at
                                ? (($winner = app(\App\Services\Ad\CampaignExperiments::class)->result($sample)) ? __('Winner :arm', ['arm' => $winner]) : __('Inconclusive'))
                                : __('Collecting results') }}</p>
                        @endif
                    </article>
                @endforeach
            </section>
        @endforeach
    </div>
@endsection
