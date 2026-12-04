<ul class="ad-review-rows" x-show="visibleStep === 6">
    @foreach(array_slice(__('business/ads.builder.steps'), 0, 5, true) as $number => $step)
        <li class="ad-review-row">
            <x-ads.icon :name="$step['icon']" type="line" class="ad-section-icon" />
            <div class="min-w-0">
                <strong>{{ $number === 5 && $fixedBudget ? __('business/ads.schedule.title') : $step['title'] }}</strong>
                <p class="ad-step-summary">
                    @switch($number)
                        @case(1) {{ $formData['title'] ?: __('business/ads.form.boost_post') }} · {{ __('business/ads.form.objectives.' . $formData['objective']) }} @break
                        @case(2) {{ $formData['source_type'] === 'post' ? ($selectedSourcePost?->title ?: str($selectedSourcePost?->content)->limit(100)) : __('labels.' . $formData['media_type']) }} @break
                        @case(3) {{ $formData['cta_text'] }} @break
                        @case(4) {{ implode(', ', $targetTopicChips) ?: __('Broad audience') }} @break
                        @case(5) @if($fixedBudget) {{ $formData['schedule_mode'] === 'scheduled' ? $formData['start_date'] . ' ' . $formData['start_time'] : __('business/ads.schedule.automatic') }} · Asia/Dhaka @else {{ $formData['start_at'] ?: __('business/ads.builder.after_approval') }} → {{ $formData['end_at'] ?: __('business/ads.builder.no_end') }} ({{ config('app.timezone', 'UTC') }}) @endif @break
                    @endswitch

                </p>
            </div>
            <button type="button" class="ad-button ad-edit" x-on:click="act('editStep', {{ $number }})"
                aria-label="{{ __('business/ads.builder.edit_section', ['section' => $step['title']]) }}">{{ __('business/ads.builder.edit') }}</button>
        </li>
    @endforeach
</ul>
