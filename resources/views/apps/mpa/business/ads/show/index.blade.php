@extends('businessLayout::index')

@section('pageContent')
    @if(session('campaign-action'))
        <p class="ad-notice" role="status">{{ session('campaign-action') }}</p>
    @endif
    @if($campaignDeposit)
        @php
            $depositFailed = session('campaign-deposit-error') === $campaignDeposit->payment_uuid;
        @endphp
        <div class="ad-notice" role="status">
            @if($campaignDeposit->status->isCompleted())
                {{ \App\Services\Ad\FixedViewCampaignBudget::canResume($adData) ? __('Funds added. Resume your campaign.') : __('Funds added to your wallet.') }}
            @elseif($campaignDeposit->status->isPending() && ! $depositFailed)
                {{ __('Your deposit is awaiting payment confirmation.') }}
                <a class="underline" href="{{ route('business.ads.show', ['adId' => $adData->id, 'deposit' => $campaignDeposit->payment_uuid]) }}">{{ __('Check payment status') }}</a>
            @else
                {{ __('Your deposit could not be confirmed. Check your balance before trying again.') }}
            @endif
        </div>
    @endif
    @if($adData->archived_at)
        <p class="ad-notice">{{ __('Archived') }}</p>
    @endif
    @php
        $pendingUpdate = $adData->revisions()->where('state', 'submitted')->exists();
        $workingUpdate = $adData->revisions()->where('state', 'draft')->exists();
        $lastUpdate = $adData->revisions()->latest('id')->first();
    @endphp
    @if($pendingUpdate || $workingUpdate || $lastUpdate?->state === 'rejected' || $adData->approval->isRejected())
        <div role="{{ $adData->approval->isRejected() ? 'alert' : 'status' }}" class="ad-notice">
            @if($pendingUpdate) {{ __('Update in review') }} @endif
            @if($workingUpdate) {{ __('Unpublished changes') }} @endif
            @if($lastUpdate?->state === 'rejected') {{ __('Update rejected') }}: {{ $lastUpdate->rejection_reason }} @endif
            @if($adData->approval->isRejected())
                <p class="font-semibold">{{ __('business/ads.rejected_campaign') }}</p>
                @if(filled($adData->rejection_reason))
                    <p>{{ __('business/ads.review_feedback') }}: {{ $adData->rejection_reason }}</p>
                @endif
                <a class="mt-2 inline-block underline" href="{{ route('business.ads.edit', $adData->id) }}">{{ __('business/ads.fix_and_resubmit') }}</a>
            @endif
        </div>
    @endif

    <x-page-title titleText=" {{ __('business/ads.show_title') }}"></x-page-title>
    <div class="business-ad-results-shell" x-data="alpineComponent">
        @if($partialFunding && \App\Services\Ad\FixedViewCampaignBudget::canResume($adData))
            <form id="resume-campaign" method="POST" action="{{ route('business.ads.publish', $adData) }}" hidden>
                @csrf
            </form>
        @endif
        <x-sided-content>
            <x-slot:sideContent>
                <div id="campaign-creative"><x-entity.previews.ad :adData="$adData"></x-entity.previews.ad></div>
                @if($adData->billing_policy_version === \App\Services\Ad\BangladeshAdBudget::VERSION)
                    @php($scheduleStatus = app(\App\Services\Ad\BangladeshAdBudget::class)->scheduleStatus($adData))
                    <div class="mt-4 rounded-2xl border border-bord-pr px-5 py-4">
                        <p>{{ __('business/ads.schedule.' . $scheduleStatus) }} · {{ __('business/ads.schedule.timezone') }}</p>
                        @if($adData->start_at)
                            <p class="text-par-s">{{ __('business/ads.schedule.start_date') }} {{ $adData->start_at->copy()->setTimezone('Asia/Dhaka')->format('M j, Y, H:i') }}</p>
                        @endif
                        @if($adData->end_at)
                            <p class="text-par-s">{{ __('business/ads.schedule.end') }} {{ $adData->end_at->copy()->setTimezone('Asia/Dhaka')->format('M j, Y, H:i') }}</p>
                        @endif
                        @if($adData->renew_once || $adData->renewal_outcome)
                            @php($renewalStatus = $adData->renewal_outcome ?? 'pending')
                            <p class="mt-2 text-par-s">{{ __('business/ads.schedule.renewal_' . $renewalStatus) }}</p>
                            @if(in_array($renewalStatus, ['pending', 'reserved'], true))
                                @php($renewalStart = $adData->renewal_at ?? $adData->end_at)
                                <p class="text-par-s">{{ __('business/ads.schedule.renew_budget') }} USD {{ number_format(\App\Services\Ad\BangladeshAdRenewal::periodCents($adData) / 100, 2) }}</p>
                                @if($renewalStart)
                                    <p class="text-par-s">{{ __('business/ads.schedule.renew_start') }} {{ $renewalStart->copy()->setTimezone('Asia/Dhaka')->format('M j, Y, H:i') }}</p>
                                @endif
                            @endif
                            @if($renewalStatus === 'pending' && !$adData->end_at?->isPast())
                                @if($adData->renewal_warned_at && $renewalStart?->isFuture())
                                    <p class="text-par-s">{{ __('business/ads.schedule.renewal_balance_warning') }}</p>
                                @endif
                                <form class="mt-2" method="post" action="{{ route('business.ads.disable-renewal', $adData->id) }}">
                                    @csrf
                                    <button class="underline text-par-s" type="submit">{{ __('business/ads.schedule.stop_renewal') }}</button>
                                </form>
                            @endif
                        @endif
                        @if($adData->pause_reason === 'unsupported_currency')
                            <p class="text-par-s">{{ __('business/ads.pause_reasons.unsupported_currency') }}</p>
                        @endif
                    </div>
                @elseif($adData->status->isPaused())
                    <div class="mt-4">
                        <div class="bg-lime-50 border-lime-300 border rounded-2xl py-4 px-5">
                            <p class="text-lime-800 text-par-s font-normal">
                                {{ __('business/ads.ad_is_paused') }}
                                @if($adData->pause_reason)
                                    {{ __('business/ads.pause_reasons.' . $adData->pause_reason) }}
                                @endif
                            </p>
                        </div>
                    </div>
                @endif
                @if(($adData->isPostSourced() || $adData->promoted_product_id) && ! $adData->isSourceAvailable())
                    <div class="mt-4">
                        <div class="bg-amber-50 border-amber-300 border rounded-2xl py-4 px-5">
                            <p class="text-amber-800 text-par-s font-normal">
                                {{ $adData->promoted_product_id ? __('This Marketplace product is currently unavailable.') : __('business/ads.source_unavailable') }}
                            </p>
                        </div>
                    </div>
                @endif
            </x-slot:sideContent>
            @if(!empty($deliveryQuality))
                <section class="mb-6 rounded-xl border p-4">
                    <h3>{{ __('Verified campaign audience') }}</h3>
                    <p>{{ __('Qualified impressions') }}: {{ $deliveryQuality['qualified'] }} · {{ __('Unique reach') }}: {{ $deliveryQuality['reach'] }} · {{ __('Frequency') }}: {{ $deliveryQuality['frequency'] }}</p>
                    <p>{{ __('Unique engaged viewers') }}: {{ $deliveryQuality['engaged_viewers'] }} · {{ __('Observed exposures (not charges)') }}: {{ $deliveryQuality['observed_exposures'] }}</p>
                    <small>{{ __('Self, QA and historical unknown traffic are excluded. Observed exposures are separate from billing and post views.') }}</small>
                </section>
            @endif
            @if(config('post_engagement.lifecycle') && $adData->pause_reason === 'post_unavailable')
                <div class="mb-4 rounded-xl border border-amber-300 bg-amber-50 p-4 text-amber-900">
                    <p>{{ __('business/ads.pause_reasons.post_unavailable') }}</p>
                    @if(($adData->sourcePost ?? $adData->engagementPost)?->status === \App\Enums\Post\PostStatus::DELETED)
                        <form method="POST" action="{{ route('business.ads.post.restore', $adData->id) }}" class="mt-3">
                            @csrf
                            <button type="submit" class="underline">{{ __('Restore linked post') }}</button>
                        </form>
                    @endif
                </div>
            @endif
            <div class="mb-4">
                <x-entity.header
                    avatarUrl="{{ $adData->user->avatar_url }}"
                    name="{{ $adData->user->name }}"
                caption="{{ $adData->user->caption }}">

                    <x-slot:controlOptions>
                        <x-ui.dropdown.dropdown>
                            <x-slot:dropdownButton>
                                <span class="opacity-50 hover:opacity-100">
                                    <x-ui.buttons.icon></x-ui.buttons.icon>
                                </span>
                            </x-slot:dropdownButton>
                            @if($adData->approval->isApproved() && ! $adData->archived_at)
                                @if($partialFunding ? \App\Services\Ad\FixedViewCampaignBudget::canResume($adData) : (($adData->status->isPaused() || $adData->pause_reason === 'insufficient_funds') && $adData->pause_reason !== 'admin_pause' && !$resumeBlockedByFunds))
                                    <x-ui.dropdown.item x-on:click="publishAd" itemText="{{ __('Resume') }}">
                                        <x-slot:itemIcon>
                                            <x-ui-icon type="line" name="eye"></x-ui-icon>
                                        </x-slot:itemIcon>
                                    </x-ui.dropdown.item>
                                @elseif($adData->status->isPublished())
                                    <x-ui.dropdown.item x-on:click="pauseAd" itemText="{{ __('business/dd.ad.pause_ad') }}">
                                        <x-slot:itemIcon>
                                            <x-ui-icon type="line" name="eye-off"></x-ui-icon>
                                        </x-slot:itemIcon>
                                    </x-ui.dropdown.item>
                                @endif
                            @endif

                            <x-ui.dropdown.item tag="a" href="{{ route('business.ads.edit', $adData->id) }}" itemText="{{ __('business/dd.ad.edit_ad') }}">
                                <x-slot:itemIcon>
                                    <x-ui-icon type="line" name="edit-03"></x-ui-icon>
                                </x-slot:itemIcon>
                            </x-ui.dropdown.item>
                            <x-div></x-div>

                            <x-ui.dropdown.item x-on:click="deleteAd" :danger="true" itemText="{{ $adData->archived_at ? __('Restore') : __('Archive') }}">
                                <x-slot:itemIcon>
                                    <x-ui-icon type="line" name="trash-04"></x-ui-icon>
                                </x-slot:itemIcon>
                            </x-ui.dropdown.item>
                        </x-ui.dropdown.dropdown>
                    </x-slot:controlOptions>
                </x-entity.header>
            </div>
            <nav class="campaign-search mb-4" aria-label="{{ __('Campaign details') }}">
                @foreach(['overview' => __('Overview'), 'delivery' => __('Delivery'), 'creative' => __('Creative'), 'activity' => __('Activity'), 'spend' => __('Spend')] as $section => $label)
                    <a class="ad-button" href="#campaign-{{ $section }}">{{ $label }}</a>
                @endforeach
                @if(config('ads.campaign_advanced') && $adData->approval->isApproved())
                    <a class="ad-button" href="{{ route('business.ads.advanced', $adData) }}">{{ __('Ad sets and tests') }}</a>
                @endif
                @if($adData->objective === 'lead')
                    <a class="ad-button" href="{{ route('business.ads.leads', $adData) }}">{{ __('View leads (:count)', ['count' => $adData->leads()->count()]) }}</a>
                @endif
            </nav>
            <div class="mb-4" id="campaign-overview">
                <x-entity.title title="{{ __('business/ads.about_ad') }}" captionTitle="{{ __('business/ads.last_show_date') }}" caption="{{ $adData->last_show_at ? $adData->last_show_at->getFormatted() : __('labels.never') }}"></x-entity.title>
            </div>
            <div class="mb-6" id="campaign-spend">
                @if(!empty($analyticsRange['from']))
                    <p class="ad-help">{{ __('Spend in selected dates') }}
                        {{ $recordedSpend === null ? __('No dated charge records') : \App\Support\Num::currency($recordedSpend, $adData->user?->wallet?->currency) }}
                    </p>
                    <p class="ad-help">{{ __('Lifetime budget and spend') }}</p>
                @endif
                <x-counter.counter>
                    <x-counter.counter-item counterValue="{{ $adData->formatted_spent_budget }}" captionText="{{ __('business/ads.spent_budget') }}"></x-counter.counter-item>
                    <x-counter.counter-item counterValue="{{ $adData->formatted_total_budget }}" captionText="{{ __('business/ads.total_budget') }}"></x-counter.counter-item>
                    <x-counter.counter-item counterValue="{{ $adData->formatted_remaining_budget }}" captionText="{{ __('business/ads.remaining_budget') }}"></x-counter.counter-item>
                    <x-counter.counter-item counterValue="{{ $adData->formatted_views_count }}" captionText="{{ __('labels.views') }}"></x-counter.counter-item>
                    <x-counter.counter-item counterValue="{{ $adData->formatted_clicks_count }}" captionText="{{ __('business/ads.clicks') }}"></x-counter.counter-item>
                </x-counter.counter>
                @if(\App\Services\Ad\FixedViewCampaignBudget::applies($adData))
                    <x-ads.fixed-view-status :ad="$adData" :advertiser="true" />
                @elseif($adData->funding_metadata)
                    <dl class="mt-3">
                        <div>{{ __('Allocated funds') }} {{ \App\Support\Num::currency((float) data_get($adData->funding_metadata, 'total_amount', 0) + (float) data_get($adData->funding_metadata, 'renewal.total_amount', 0)) }}</div>
                        <div>{{ __('Refunded funds') }} {{ \App\Support\Num::currency(data_get($adData->funding_metadata, 'refunded_amount', 0)) }}</div>
                    </dl>
                @endif
            </div>
            <div class="mb-8" id="campaign-delivery">
                <x-entity.title title="Campaign analytics"></x-entity.title>
                <form method="GET" action="{{ route('business.ads.show', $adData) }}" class="campaign-save-bar mb-4">
                    <label>{{ __('From') }} <input type="date" name="from" value="{{ $analyticsRange['from'] ?? '' }}" class="ad-button" required></label>
                    <label>{{ __('To') }} <input type="date" name="to" value="{{ $analyticsRange['to'] ?? '' }}" class="ad-button" required></label>
                    <button type="submit" class="ad-button">{{ __('Apply dates') }}</button>
                    <a class="ad-button" download href="{{ route('business.ads.show', [$adData, ...request()->only('from', 'to'), 'format' => 'csv']) }}">{{ __('Export CSV') }}</a>
                    <span>{{ $analyticsTimezone }}</span>
                    @if(!empty($analyticsRange['from']))
                        <a class="ad-button" href="{{ route('business.ads.show', $adData) }}">{{ __('All time') }}</a>
                    @endif
                </form>
                <x-line-table.table>
                    <x-line-table.row>
                        <x-slot:labelText>Unique reach</x-slot:labelText>
                        <x-slot:labelValue>{{ $adAnalytics['reach'] }}</x-slot:labelValue>
                    </x-line-table.row>
                    <x-line-table.row>
                        <x-slot:labelText>CTR</x-slot:labelText>
                        <x-slot:labelValue>{{ number_format($adAnalytics['ctr'], 2) }}%</x-slot:labelValue>
                    </x-line-table.row>
                    <x-line-table.row>
                        <x-slot:labelText>CTA clicks</x-slot:labelText>
                        <x-slot:labelValue>{{ $adAnalytics['cta_clicks'] }}</x-slot:labelValue>
                    </x-line-table.row>
                    @if($adData->objective === 'lead')
                        <x-line-table.row>
                            <x-slot:labelText>{{ __('Leads') }}</x-slot:labelText>
                            <x-slot:labelValue>{{ $adAnalytics['leads'] }}</x-slot:labelValue>
                        </x-line-table.row>
                    @endif
                    @if($adData->promoted_product_id)
                        <x-line-table.row>
                            <x-slot:labelText>{{ __('Verified Marketplace visits') }}</x-slot:labelText>
                            <x-slot:labelValue>{{ $adAnalytics['landing_visits'] }}</x-slot:labelValue>
                        </x-line-table.row>
                    @endif
                    @if($adData->destination_type === 'zulors_message' || $adAnalytics['chat_opens'])
                        <x-line-table.row>
                            <x-slot:labelText>{{ __('Chat opened') }}</x-slot:labelText>
                            <x-slot:labelValue>{{ $adAnalytics['chat_opens'] }}</x-slot:labelValue>
                        </x-line-table.row>
                        <x-line-table.row>
                            <x-slot:labelText>{{ __('First ad message') }}</x-slot:labelText>
                            <x-slot:labelValue>{{ $adAnalytics['first_ad_messages'] }}</x-slot:labelValue>
                        </x-line-table.row>
                    @endif
                    @if($adAnalytics['outcomes'] !== null)
                        <x-line-table.row>
                            <x-slot:labelText>{{ __('Campaign results') }}</x-slot:labelText>
                            <x-slot:labelValue>
                                {{ number_format($adAnalytics['outcomes']) }}
                                @if($adAnalytics['cost_per_outcome'] !== null)
                                    · {{ \App\Support\Num::currency($adAnalytics['cost_per_outcome'], $adData->user?->wallet?->currency) }} {{ __('per result') }}
                                @endif
                            </x-slot:labelValue>
                        </x-line-table.row>
                    @endif
                    @foreach($adAnalytics['placements'] as $placement => $stats)
                        <x-line-table.row>
                            <x-slot:labelText>{{ ucfirst($placement) }} performance</x-slot:labelText>
                            <x-slot:labelValue>
                                {{ $stats['served'] }} served / {{ $stats['viewable_impressions'] }} viewable /
                                @if(\App\Services\Ad\FixedViewCampaignBudget::isHybrid($adData))
                                    {{ $stats['billable_impressions'] }} billable impressions + {{ $stats['billable_clicks'] }} billable clicks /
                                @else
                                    {{ \App\Services\Ad\FixedViewCampaignBudget::billsClicks($adData) ? $stats['billable_clicks'].' '.__('billable clicks') : $stats['billable_impressions'].' '.__('billable impressions') }} /
                                @endif
                                {{ $stats['reach'] }} reach / {{ number_format($stats['frequency'], 2) }} avg frequency / {{ $stats['video_views'] }} video views / {{ $stats['three_second_views'] }} 3-second views / {{ $stats['completions'] }} completions / {{ number_format($stats['watch_seconds'], 1) }} watch seconds / {{ $stats['clicks'] }} CTA clicks / {{ number_format($stats['ctr'], 2) }}% CTR / {{ $stats['reported_conversions'] }} reported conversions / {{ $stats['hide_report'] }} hide/report
                            </x-slot:labelValue>
                        </x-line-table.row>
                    @endforeach
                </x-line-table.table>
                @if($adAnalytics['creatives']->isNotEmpty())
                    <details class="mt-4">
                        <summary>{{ __('Creative performance') }}</summary>
                        <x-line-table.table>
                            @foreach($adAnalytics['creatives'] as $creative)
                                <x-line-table.row>
                                    <x-slot:labelText>
                                        {{ ucfirst($creative->placement) }} · {{ __('Asset :id', ['id' => $creative->creative_asset_id]) }}
                                        @if($creative->experiment_arm) · {{ __('Variant :id', ['id' => $creative->campaign_variant_id]) }} ({{ $creative->experiment_arm }}) @endif
                                    </x-slot:labelText>
                                    <x-slot:labelValue>
                                        {{ __(':served served · :views viewable', ['served' => $creative->served, 'views' => $creative->viewable]) }}
                                        @if(\App\Services\Ad\FixedViewCampaignBudget::isHybrid($adData))
                                            · {{ __(':views billable impressions + :clicks billable clicks', ['views' => (int) $creative->billable, 'clicks' => (int) $creative->billable_clicks]) }}
                                        @else
                                            · {{ __(':billable billable', ['billable' => (int) (\App\Services\Ad\FixedViewCampaignBudget::billsClicks($adData) ? $creative->billable_clicks : $creative->billable)]) }}
                                        @endif
                                        · {{ __(':watch watch seconds · :completed completed · :clicks CTA clicks · :negative hide/report', [
                                            'watch' => number_format((float) $creative->watch_seconds, 1), 'completed' => (int) $creative->completions,
                                            'clicks' => $creative->clicks, 'negative' => (int) $creative->hide_report,
                                        ]) }}
                                        · {{ number_format($creative->ctr, 2) }}% CTR
                                        · {{ \App\Support\Num::currency($creative->charged_cents / 100, $adData->user?->wallet?->currency) }} {{ __('spent') }}
                                        · {{ $creative->outcomes === null ? __('Verified outcomes unavailable') : __(':total goal outcomes', ['total' => $creative->outcomes]) }}
                                    </x-slot:labelValue>
                                </x-line-table.row>
                            @endforeach
                        </x-line-table.table>
                    </details>
                @endif
            </div>
            <div class="mb-8">
                <x-line-table.table>
                    <x-line-table.row>
                        <x-slot:labelText>
                            {{ __('labels.publisher') }}
                        </x-slot:labelText>
                        <x-slot:labelValue>
                            {{ $adData->user->name }} ({{ $adData->user->caption }})
                        </x-slot:labelValue>
                    </x-line-table.row>
                    @if(! $adData->approval->isApproved())
                        <x-line-table.row>
                            <x-slot:labelText>
                                {{ __('labels.approval') }}
                            </x-slot:labelText>
                            <x-slot:labelValue>
                                <span class="text-red-900">
                                    {{ $adData->approval->label() }} {{ $adData->approval->emoji() }}
                                </span>
                            </x-slot:labelValue>
                        </x-line-table.row>
                    @endif
                    <x-line-table.row>
                        <x-slot:labelText>
                            {{ __('labels.status') }}
                        </x-slot:labelText>
                        <x-slot:labelValue>
                            {{ $adData->status->label() }} {{ $adData->status->emoji() }}
                        </x-slot:labelValue>
                    </x-line-table.row>

                    @if(\App\Services\Ad\FixedViewCampaignBudget::applies($adData))
                        <x-line-table.row>
                            <x-slot:labelText>{{ __('Billing events') }}</x-slot:labelText>
                            <x-slot:labelValue>
                                @if(\App\Services\Ad\FixedViewCampaignBudget::isHybrid($adData))
                                    {{ __('Qualified views, plus qualified ad button clicks when a button is present') }}
                                @elseif(\App\Services\Ad\FixedViewCampaignBudget::billsClicks($adData))
                                    {{ __('Qualified ad button clicks') }}
                                @else
                                    {{ __('Qualified views') }}
                                @endif
                            </x-slot:labelValue>
                        </x-line-table.row>
                    @else
                        <x-line-table.row>
                            <x-slot:labelText>{{ __('business/ads.price_per_view') }}</x-slot:labelText>
                            <x-slot:labelValue>{{ $adData->formatted_price_per_view }}</x-slot:labelValue>
                        </x-line-table.row>
                    @endif

                    <x-line-table.row>
                        <x-slot:labelText>
                            {{ __('business/ads.allocated_budget') }}
                        </x-slot:labelText>
                        <x-slot:labelValue>
                            {{ $adData->formatted_total_budget }}
                        </x-slot:labelValue>
                    </x-line-table.row>
                    @if($adData->funding_metadata)
                        <x-line-table.row>
                            <x-slot:labelText>
                                {{ __('business/ads.reward_credit_budget') }}
                            </x-slot:labelText>
                            <x-slot:labelValue>
                                {{ \App\Support\Num::currency((float) data_get($adData->funding_metadata, 'reward_amount', 0)) }}
                            </x-slot:labelValue>
                        </x-line-table.row>
                        <x-line-table.row>
                            <x-slot:labelText>
                                {{ __('business/ads.cash_budget') }}
                            </x-slot:labelText>
                            <x-slot:labelValue>
                                {{ \App\Support\Num::currency((float) data_get($adData->funding_metadata, 'cash_amount', 0)) }}
                            </x-slot:labelValue>
                        </x-line-table.row>
                    @endif
                    <x-line-table.row>
                        <x-slot:labelText>
                            {{ __('business/ads.total_budget') }}
                        </x-slot:labelText>
                        <x-slot:labelValue>
                            {{ $adData->formatted_total_budget }}
                        </x-slot:labelValue>
                    </x-line-table.row>
                    <x-line-table.row>
                        <x-slot:labelText>
                            {{ __('business/ads.spent_budget') }}
                        </x-slot:labelText>
                        <x-slot:labelValue>
                            {{ $adData->formatted_spent_budget }}
                        </x-slot:labelValue>
                    </x-line-table.row>
                    <x-line-table.row>
                        <x-slot:labelText>
                            {{ __('labels.views') }}
                        </x-slot:labelText>
                        <x-slot:labelValue>
                            {{ $adData->formatted_views_count }}
                        </x-slot:labelValue>
                    </x-line-table.row>
                    <x-line-table.row>
                        <x-slot:labelText>
                            {{ __('business/ads.clicks') }}
                        </x-slot:labelText>
                        <x-slot:labelValue>
                            {{ $adData->formatted_clicks_count }}
                        </x-slot:labelValue>
                    </x-line-table.row>
                    <x-line-table.row>
                        <x-slot:labelText>
                            {{ __('business/ads.remaining_budget') }}
                        </x-slot:labelText>
                        <x-slot:labelValue>
                            {{ $adData->formatted_remaining_budget }}
                        </x-slot:labelValue>
                    </x-line-table.row>
                    <x-line-table.row>
                        <x-slot:labelText>
                            {{ __('business/ads.target_topics') }}
                        </x-slot:labelText>
                        <x-slot:labelValue>
                            {{ $adData->target_topics_text ?: __('labels.not_available') }}
                        </x-slot:labelValue>
                    </x-line-table.row>
                </x-line-table.table>
            </div>
            <div class="mb-2">
                <x-entity.title title="{{ __('business/ads.ad_show_stats') }}" caption="{{ __('Daily delivery · Dhaka time') }}"></x-entity.title>
            </div>
            <div class="mb-6">
                @if($analyticsDays->isEmpty())
                    <p>{{ __('No recorded delivery events in this date range.') }}</p>
                @else
                    <div id="chart" class="bg-input-pr" data-daily="{{ json_encode($analyticsDays) }}"
                        data-views="{{ __('Viewable impressions') }}" data-clicks="{{ __('CTA clicks') }}"></div>
                @endif
            </div>
            <section class="mb-6" id="campaign-activity">
                <x-entity.title :title="__('Activity')"></x-entity.title>
                <x-line-table.table>
                    @forelse($campaignActivity as $activity)
                        <x-line-table.row>
                            <x-slot:labelText>{{ __(ucfirst(str_replace('_', ' ', $activity->action))) }}</x-slot:labelText>
                            <x-slot:labelValue>
                                {{ \Illuminate\Support\Carbon::parse($activity->created_at, 'UTC')->setTimezone('Asia/Dhaka')->format('d M Y H:i') }}
                                @if($activity->actor_id)<small>{{ __('Account') }} #{{ $activity->actor_id }}</small>@endif
                                @if($activity->reason)<p>{{ $activity->reason }}</p>@endif
                            </x-slot:labelValue>
                        </x-line-table.row>
                    @empty
                        <p>{{ __('No campaign activity recorded yet.') }}</p>
                    @endforelse
                </x-line-table.table>
            </section>
            <div class="block">
                <div class="mb-2">
                    <x-entity.title title="{{ __('labels.additional_info') }}"></x-entity.title>
                </div>
                <x-striped-table.table>
                    <x-striped-table.row>
                        <x-slot:labelText>
                            #ID
                        </x-slot:labelText>
                        <x-slot:labelValue>
                            {{ $adData->formatted_id }}
                        </x-slot:labelValue>
                    </x-striped-table.row>
                    <x-striped-table.row>
                        <x-slot:labelText>
                            {{ __('labels.create_date') }}
                        </x-slot:labelText>
                        <x-slot:labelValue>
                            {{ $adData->created_at->getFormatted() }}
                        </x-slot:labelValue>
                    </x-striped-table.row>
                </x-striped-table.table>
            </div>
        </x-sided-content>
    </div>

    <script >
        const alpineComponent = {
            deleteAd: () => {
                Alpine.store('confirmModal').open({
                    title: @js($adData->archived_at ? __('Restore campaign') : __('Archive campaign')),
                    desc: @js($adData->archived_at ? __('Restore this campaign to the list without resuming delivery?') : __('Archive this campaign and stop delivery? Its reports will remain available.')),
                    formAction: @js(route($adData->archived_at ? 'business.ads.archive.restore' : 'business.ads.archive', $adData->id)),
                    confirmButtonText: @js($adData->archived_at ? __('Restore') : __('Archive'))
                });
            },
            pauseAd: () => {
                Alpine.store('confirmModal').open({
                    title: "{{ __('business/prompt.pause_ad.title') }}",
                    desc: "{{ __('business/prompt.pause_ad.description') }}",
                    formAction: "{{ route('business.ads.pause', $adData->id) }}",
					confirmButtonText: "{{ __('business/prompt.pause_ad.confirm_btn_text') }}"
                });
            },
            publishAd: () => {
                const resume = document.getElementById('resume-campaign');
                if (resume) {
                    resume.requestSubmit();
                    return;
                }
                Alpine.store('confirmModal').open({
                    title: "{{ __('business/prompt.publish_ad.title') }}",
                    desc: "{{ __('business/prompt.publish_ad.description') }}",
                    formAction: "{{ route('business.ads.publish', $adData->id) }}",
					confirmButtonText: "{{ __('business/prompt.publish_ad.confirm_btn_text') }}"
                });
            }
        };

        window.addEventListener('load', () => {
            const chart = document.querySelector('#chart');
            if (!chart) return;
            const daily = JSON.parse(chart.dataset.daily);
            window.__businessActiveChart = new ApexCharts(chart, {
                chart: { type: 'area', height: 240, toolbar: { show: false } },
                series: [
                    { name: chart.dataset.views, data: daily.map(day => day.views) },
                    { name: chart.dataset.clicks, data: daily.map(day => day.clicks) }
                ],
                xaxis: { categories: daily.map(day => day.day) }
            });
            window.__businessActiveChart.render();
        });
    </script>
@endsection

@push('scripts')
    @vite('resources/js/mpa/apexcharts.js')
@endpush
