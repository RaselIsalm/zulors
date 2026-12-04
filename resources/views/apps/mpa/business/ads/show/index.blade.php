@extends('businessLayout::index')

@section('pageContent')
    @php
        $pendingUpdate = $adData->revisions()->where('state', 'submitted')->exists();
        $workingUpdate = $adData->revisions()->where('state', 'draft')->exists();
        $lastUpdate = $adData->revisions()->latest('id')->first();
    @endphp
    @if($pendingUpdate || $workingUpdate || $lastUpdate?->state === 'rejected')
        <p role="status" class="ad-notice">
            @if($pendingUpdate) {{ __('Update in review') }} @endif
            @if($workingUpdate) {{ __('Unpublished changes') }} @endif
            @if($lastUpdate?->state === 'rejected') {{ __('Update rejected') }}: {{ $lastUpdate->rejection_reason }} @endif
        </p>
    @endif

    <x-page-title titleText=" {{ __('business/ads.show_title') }}"></x-page-title>
    <div x-data="alpineComponent">
        <x-sided-content>
            <x-slot:sideContent>
                <x-entity.previews.ad :adData="$adData"></x-entity.previews.ad>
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
                @if($adData->isPostSourced() && ! $adData->isSourceAvailable())
                    <div class="mt-4">
                        <div class="bg-amber-50 border-amber-300 border rounded-2xl py-4 px-5">
                            <p class="text-amber-800 text-par-s font-normal">
                                {{ __('business/ads.source_unavailable') }}
                            </p>
                        </div>
                    </div>
                @endif
            </x-slot:sideContent>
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
                            @if($adData->approval->isApproved())
                                @if($adData->status->isPaused())
                                    <x-ui.dropdown.item x-on:click="publishAd" itemText="{{ __('business/dd.ad.publish_ad') }}">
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

                            <x-ui.dropdown.item x-on:click="deleteAd" :danger="true" itemText="{{ __('business/dd.ad.delete_ad') }}">
                                <x-slot:itemIcon>
                                    <x-ui-icon type="line" name="trash-04"></x-ui-icon>
                                </x-slot:itemIcon>
                            </x-ui.dropdown.item>
                        </x-ui.dropdown.dropdown>
                    </x-slot:controlOptions>
                </x-entity.header>
            </div>
            <div class="mb-4">
                <x-entity.title title="{{ __('business/ads.about_ad') }}" captionTitle="{{ __('business/ads.last_show_date') }}" caption="{{ $adData->last_show_at ? $adData->last_show_at->getFormatted() : __('labels.never') }}"></x-entity.title>
            </div>
            <div class="mb-6">
                <x-counter.counter>
                    <x-counter.counter-item counterValue="{{ $adData->formatted_spent_budget }}" captionText="{{ __('business/ads.spent_budget') }}"></x-counter.counter-item>
                    <x-counter.counter-item counterValue="{{ $adData->formatted_total_budget }}" captionText="{{ __('business/ads.total_budget') }}"></x-counter.counter-item>
                    <x-counter.counter-item counterValue="{{ $adData->formatted_remaining_budget }}" captionText="{{ __('business/ads.remaining_budget') }}"></x-counter.counter-item>
                    <x-counter.counter-item counterValue="{{ $adData->formatted_views_count }}" captionText="{{ __('labels.views') }}"></x-counter.counter-item>
                    <x-counter.counter-item counterValue="{{ $adData->formatted_clicks_count }}" captionText="{{ __('business/ads.clicks') }}"></x-counter.counter-item>
                </x-counter.counter>
            </div>
            <div class="mb-8">
                <x-entity.title title="Campaign analytics"></x-entity.title>
                <form method="GET" action="{{ route('business.ads.show', $adData) }}" class="campaign-save-bar mb-4">
                    <label>{{ __('From') }} <input type="date" name="from" value="{{ $analyticsRange['from'] ?? '' }}" class="ad-button" required></label>
                    <label>{{ __('To') }} <input type="date" name="to" value="{{ $analyticsRange['to'] ?? '' }}" class="ad-button" required></label>
                    <button type="submit" class="ad-button">{{ __('Apply dates') }}</button>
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
                    @foreach($adAnalytics['placements'] as $placement => $stats)
                        <x-line-table.row>
                            <x-slot:labelText>{{ ucfirst($placement) }} performance</x-slot:labelText>
                            <x-slot:labelValue>{{ $stats['served'] }} served / {{ $stats['viewable_impressions'] }} viewable / {{ $stats['billable_impressions'] }} billable / {{ $stats['reach'] }} reach / {{ number_format($stats['frequency'], 2) }} avg frequency / {{ $stats['video_views'] }} video views / {{ $stats['three_second_views'] }} 3-second views / {{ $stats['completions'] }} completions / {{ number_format($stats['watch_seconds'], 1) }} watch seconds / {{ $stats['clicks'] }} CTA clicks / {{ number_format($stats['ctr'], 2) }}% CTR / {{ $stats['verified_conversions'] }} verified conversions / {{ $stats['hide_report'] }} hide/report</x-slot:labelValue>
                        </x-line-table.row>
                    @endforeach
                </x-line-table.table>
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

                    <x-line-table.row>
                        <x-slot:labelText>
                            {{ __('business/ads.price_per_view') }}
                        </x-slot:labelText>
                        <x-slot:labelValue>
                            {{ $adData->formatted_price_per_view }}
                        </x-slot:labelValue>
                    </x-line-table.row>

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
                <x-entity.title title="{{ __('business/ads.ad_show_stats') }}" caption="{{ now()->locale(app()->getLocale())->format('F, Y') }}"></x-entity.title>
            </div>
            <div class="mb-6">
                <div id="chart" class="bg-input-pr"></div>
            </div>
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
                    title: "{{ __('business/prompt.delete_ad.title') }}",
                    desc: "{{ __('business/prompt.delete_ad.description') }}",
                    formAction: "{{ route('business.ads.destroy', $adData->id) }}"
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
                Alpine.store('confirmModal').open({
                    title: "{{ __('business/prompt.publish_ad.title') }}",
                    desc: "{{ __('business/prompt.publish_ad.description') }}",
                    formAction: "{{ route('business.ads.publish', $adData->id) }}",
					confirmButtonText: "{{ __('business/prompt.publish_ad.confirm_btn_text') }}"
                });
            }
        };

        window.addEventListener('load', () => {
            window.__businessActiveChart = new ApexCharts(document.querySelector("#chart"), {
                chart: {
                    type: 'area', // or whichever chart type you're using
                    height: 240,
                    toolbar: {
                        show: false  // This hides the zoom, pan, reset (home), and menu controls
                    }
                },
                series: [{
                    name: 'Data',
                    data: [150, 200, 170, 240, 300, 250, 220],
                }],
                xaxis: {
                    categories: ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'],
                    type: 'category',
                    labels: {
                        rotate: -90, // Rotates the datetime labels on the X-axis
                    }
                },
                grid: {
                    xaxis: {
                        lines: {
                            show: true // Enable vertical grid lines along the X-axis
                        }
                    },
                    yaxis: {
                        lines: {
                            show: false // Disable horizontal grid lines along the Y-axis (optional)
                        }
                    },
                    borderColor: '#ffffff', // Set grid lines color to light gray
                    strokeDashArray: 0, // Solid line
                    position: 'back', // Ensure grid lines are behind the chart
                }
            });
            window.__businessActiveChart.render();
        });
    </script>
@endsection

@push('scripts')
    @vite('resources/js/mpa/apexcharts.js')
@endpush
