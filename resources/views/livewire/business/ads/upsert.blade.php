<div class="business-ad-builder" data-ad-builder data-ad-schedule-now="{{ $scheduleClock }}" data-ad-schedule-end="{{ $upsertType === 'edit' && $fixedBudget ? $formData['end_at'] : '' }}" x-data="adBuilder(@js(__('business/ads.builder.step_of', ['step' => '__STEP__', 'total' => 6])), @js([
    'title' => __('business/ads.builder.required_title'),
    'placement_flags' => __('business/ads.builder.required_placements'),
    'content' => __('business/ads.builder.required_caption'),
    'creative' => __('business/ads.form.creative_required'),
    'source_post_id' => __('business/ads.form.source_post_required'),
    'daily_budget' => 'Enter a daily budget.',
    'duration_days' => 'Enter the number of days.',
    'total_budget' => __('business/ads.builder.required_budget'),
    'price_per_view' => __('business/ads.builder.required_bid'),
    'cta_text' => __('business/ads.builder.required_button_name'),
    'target_url' => __('business/ads.builder.required_destination'),
]), @js(filled($adData->user?->phone)), @js($fixedBudget), @js($stepFields))"
    x-bind:data-ad-pending="pendingAction"
    x-bind:data-ad-visible-step="visibleStep"
    x-bind:data-ad-dirty="dirty ? 'true' : 'false'"
    x-on:input="if ($event.isTrusted && $event.target.name?.startsWith('formData.')) markDirty()"
    x-on:change="if ($event.isTrusted && ($event.target.type === 'file' || $event.target.name?.startsWith('formData.'))) markDirty()"
    x-on:ad-edit-duration="editDuration()"
    x-on:ad-builder-saved.window="markSaved()"
    x-on:ad-creative-state="onTransfer($event.detail)"
    x-on:ad-validation-focus.window="onValidationError()"
    x-on:ad-confirmation-focus.window="$nextTick(() => $root.querySelector('.ad-confirmation')?.focus())"
    x-on:ad-confirmation-cancelled.window="$nextTick(() => $root.querySelector('[data-ad-review-action]')?.focus())">
    <div class="ad-builder-heading">
        <div class="ad-builder-intro"><p class="ad-eyebrow" x-text="stepLabel.replace('__STEP__', visibleStep)">{{ __('business/ads.builder.step_of', ['step' => $currentStep, 'total' => 6]) }}</p><p class="ad-help">{{ __('business/ads.builder.intro') }}</p></div>
        @if($upsertType === 'create')<button type="button" class="ad-button" x-cloak x-show="visibleStep < 6" x-on:click="act('saveDraft')" x-bind:aria-busy="pendingAction === 'saveDraft'" x-bind:data-show-progress="slowAction && pendingAction === 'saveDraft'" x-bind:disabled="Boolean(pendingAction)"><span class="ad-icon" aria-hidden="true"><x-ui-icon name="save-01" type="line" /></span>{{ __('business/ads.builder.save_draft') }}</button>@endif
    </div>
    <ol class="ad-progress" aria-label="{{ __('business/ads.builder.progress') }}">
        @foreach(__('business/ads.builder.steps') as $number => $step)
            <li>
                <button type="button" x-on:click="if (visibleStep !== {{ $number }}) act('editStep', {{ $number }})"
                    @disabled($number > min(5, $completedStep + 1))
                    x-bind:disabled="{{ $number }} > maxStep"
                    x-bind:aria-current="visibleStep === {{ $number }} ? 'step' : null"
                    @if($currentStep === $number) aria-current="step" @endif>
                    <x-ads.icon :name="$step['icon']" type="line" class="ad-progress-icon" />
                    <span class="ad-progress-label">{{ $number === 5 && $fixedBudget ? __('business/ads.schedule.title') : $step['title'] }}</span>
                    <span x-cloak x-show="lastValidatedStep >= {{ $number }}">
                        <x-ads.icon name="check-circle" type="line" class="ad-progress-done" />
                        <span class="sr-only">{{ __('business/ads.builder.complete') }}</span>
                    </span>
                </button>
            </li>
        @endforeach
    </ol>
    <p class="ad-notice ad-error" role="alert" x-show="actionFailed" x-cloak>{{ __('business/ads.builder.action_retry') }}</p>
    @if($savedMessage)<p class="ad-success" role="status" @if($adData->creative_submitted_at) x-show="!creativeTransfer.published && !creativeTransfer.submitted" @endif>{{ $savedMessage }}</p>@endif
    <p x-cloak x-show="creativeTransfer.submitted && !creativeTransfer.published && creativeTransfer.status !== 'failed' && creativeTransfer.status !== 'cancelled'" class="ad-notice" role="status">{{ __('business/ads.builder.preparing_video') }}</p>
    <p x-cloak x-show="creativeTransfer.submitted && ['failed', 'cancelled'].includes(creativeTransfer.status)" class="ad-error" role="alert">{{ __('business/ads.builder.creative_pending_failed') }}</p>
    <p x-cloak x-show="creativeTransfer.published" class="ad-success" role="status">{{ __('business/ads.builder.submitted') }} <a class="ad-policy-link" href="{{ route('business.ads.index') }}">{{ __('business/ads.builder.view_campaigns') }}</a></p>
    <p class="ad-help ad-dirty-status" x-cloak x-show="dirty" x-text="dirty ? @js(__('business/ads.builder.unsaved')) : ''" aria-live="polite"></p>
    <div class="ad-error-summary" role="alert" tabindex="-1" x-show="clientError" x-cloak x-text="clientError"></div>
    <p class="ad-help" role="status" x-show="waitingForCreative" x-cloak>{{ __('business/ads.builder.checking_media') }}</p>
    @if($errors->any())<div class="ad-error-summary" role="alert" tabindex="-1" x-show="showServerErrors"><strong>{{ __('business/ads.builder.fix_errors') }}</strong><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    <form x-on:submit.prevent="act('nextStep')" novalidate>
        <div class="ad-review-layout {{ $currentStep === 6 ? 'is-review' : '' }}" x-bind:class="{ 'is-review': visibleStep === 6 }">
            @if($currentStep === 6 && $reviewFingerprint)
                <section class="ad-review-panel" data-ad-step="6" x-show="visibleStep === 6" aria-label="{{ __('business/ads.builder.review') }}">
                    <div class="ad-section-heading">
                        <x-ads.icon name="eye" type="line" class="ad-section-icon" />
                        <div>
                            <h2 tabindex="-1">{{ __('business/ads.builder.review') }}</h2>
                            <p>{{ __('business/ads.builder.review_help') }}</p>
                        </div>
                    </div>
                    <x-ads.preview :data="$previewData" :placements="$formData['placement_flags']" :advertiser="$adData->user" :destination="$formData['destination_type']" />
                    <p class="ad-success" x-show="$wire.formData.source_type === 'post' || !creativeTransfer.id || creativeTransfer.status === 'ready'"><span class="ad-icon" aria-hidden="true"><x-ui-icon name="check-circle" type="line" /></span>{{ __('business/ads.builder.ready') }}</p>
                    <p class="ad-help" x-cloak x-show="$wire.formData.source_type === 'creative' && creativeTransfer.id && ['uploading', 'processing'].includes(creativeTransfer.status)">
                        {{ __('business/ads.builder.creative_review_pending') }}
                    </p>
                </section>
            @endif
            <div class="ad-sections">
                @if($currentStep === 6)<h2 class="ad-review-details" x-show="visibleStep === 6">{{ __('business/ads.builder.review_details') }}</h2>@endif
                @foreach(__('business/ads.builder.steps') as $number => $step)
                    @if($number < 6)
                    <section class="ad-section" data-ad-step="{{ $number }}"
                        data-saved-creative="{{ $number === 2 && ! $removeMain ? $adMedia->first()?->type->value : '' }}"
                        x-bind:class="{ 'is-current': visibleStep === {{ $number }} }"
                        x-show="visibleStep === {{ $number }}"
                        @if(!in_array($currentStep, [$number, 6], true)) style="display:none" @endif
                        wire:key="ad-step-{{ $number }}">
                        <div class="ad-section-heading">
                            <x-ads.icon :name="$step['icon']" type="line" class="ad-section-icon" />
                            <div><h2 tabindex="-1">{{ $number === 5 && $fixedBudget ? __('business/ads.schedule.title') : $step['title'] }}</h2><p>{{ $fixedBudget && $number === 5 ? __('business/ads.schedule.intro') : ($number === 4 && $fixedBudget ? 'Set your daily budget and choose an audience in Bangladesh.' : $step['help']) }}</p></div>
                        </div>
                        <div x-show="visibleStep === {{ $number }}" @if($currentStep !== $number) style="display:none" @endif class="ad-section-body">
                            @include('livewire.business.ads.steps.' . $number)
                            <div class="ad-step-actions">
                                @if($number > 1)<button type="button" class="ad-button" x-on:click="act('editStep', {{ $number - 1 }})"><x-ads.icon name="arrow-left" type="solid" />{{ __('business/ads.builder.back') }}</button>@endif
                                <button type="submit" class="ad-button ad-primary" wire:key="ad-continue-{{ $number }}"
                                    x-bind:disabled="stepIsBusy({{ $number }}) || Boolean(pendingAction && pendingAction !== 'nextStep')"
                                    x-bind:aria-busy="stepIsBusy({{ $number }})"
                                    x-bind:data-show-progress="slowAction && stepIsBusy({{ $number }})">
                                    <span class="ad-continue-label">
                                        <span x-bind:class="{ 'invisible': slowAction && stepIsBusy({{ $number }}) }">{{ __('business/ads.builder.' . ($number === 5 ? 'review' : 'continue')) }}</span>
                                        <span x-cloak x-bind:class="{ 'invisible': !(slowAction && stepIsBusy({{ $number }})) }">{{ __('business/ads.builder.checking_step') }}</span>
                                    </span>
                                    <span class="ad-icon" aria-hidden="true"><x-ui-icon name="chevron-right" type="line" /></span>
                                </button>
                            </div>
                        </div>
                    </section>
                    @endif
                @endforeach
                @if($currentStep === 6 && $reviewFingerprint)
                    @include('livewire.business.ads.steps.review-rows')
                    <div class="ad-review-summary" x-show="visibleStep === 6">
                        @if($fixedBudget)
                            <div x-data="adSchedule">@include('livewire.business.ads.steps.schedule-summary')</div>
                            @include('livewire.business.ads.steps.budget-summary')
                        @else
                            @include('livewire.business.ads.steps.review-budget')
                        @endif
                    </div>
                    @include('livewire.business.ads.steps.review-submit')
                @endif
            </div>

        </div>
    </form>
    <p x-show="slowAction && (pendingAction !== 'nextStep' || stepIsBusy(visibleStep))" x-cloak class="sr-only" role="status">{{ __('business/ads.builder.working') }}</p>
</div>
