<div class="business-ad-builder" data-ad-builder x-data="adBuilder(@js(__('business/ads.builder.step_of', ['step' => '__STEP__', 'total' => 6])), @js([
    'title' => __('business/ads.builder.required_title'),
    'placement_flags' => __('business/ads.builder.required_placements'),
    'content' => __('business/ads.builder.required_caption'),
    'creative' => __('business/ads.form.creative_required'),
    'source_post_id' => __('business/ads.form.source_post_required'),
    'total_budget' => __('business/ads.builder.required_budget'),
    'price_per_view' => __('business/ads.builder.required_bid'),
    'cta_text' => __('business/ads.builder.required_button_name'),
    'target_url' => __('business/ads.builder.required_destination'),
    'invalid_url' => __('Enter a valid destination URL.'),
    'invalid_budget' => __('Enter a budget within the allowed range.'),
    'invalid_bid' => __('Enter a bid within the allowed range.'),
    'end_at' => __('Choose an end date on or after the start date.'),
    'frequency_cap' => __('Enter a whole number between 1 and 100.'),
    'daily_budget' => __('Enter a daily budget within the allowed range.'),
    'duration_days' => __('Enter a supported duration in whole days.'),
    'start_date' => __('Choose a start date.'),
    'start_time' => __('Choose a start time.'),
    'past_start' => __('business/ads.schedule.future_start'),
]), @js(filled($adData->user?->phone)), @js([
    'steps' => \App\Services\Ad\AdBuilderPersistence::STEP_FIELDS,
    'ctas' => __('business/ads.builder.ctas'),
    'objectives' => __('business/ads.form.objectives'),
    'placements' => collect(['feed', 'reels', 'sidebar'])->mapWithKeys(fn ($item) => [$item => __('business/ads.form.'.$item)]),
    'categories' => __('business/ads.form.target_categories'),
    'currency' => config('app.default_currency') ?: 'USD',
    'fixedBudget' => $fixedBudget,
    'newCampaign' => $upsertType === 'create' && !$revisionId,
    'destinationIcons' => collect(array_keys(__('business/ads.form.destinations')))->mapWithKeys(fn ($item) => [$item => \App\Services\Ad\AdDestinationResolver::icon($item)]),
    'limits' => [
        'title' => config('ads.ad.validation.title.max'),
        'content' => config('ads.ad.validation.content.max'),
        'cta' => config('ads.ad.validation.cta_text.max'),
        'url' => config('ads.ad.validation.target_url.max'),
        'budget' => array_values(config('ads.ad.validation.total_budget')),
        'bid' => array_values(config('ads.price_per_view_limits')),
        'daily' => [max(config('ads.bangladesh.min_daily'), $fixedRateCents / 100), config('ads.bangladesh.max_daily')],
        'days' => config('ads.bangladesh.max_days'),
    ],
    'messages' => [
        'saving' => __('Saving…'), 'unsaved' => __('Unsaved changes'), 'allSaved' => __('All changes saved'),
        'saved' => __('Saved · __TIME__'), 'offline' => __('Offline — changes are waiting to sync.'),
        'failed' => __('Could not save'), 'session' => __('Your session expired. Sign in again to sync this draft.'),
        'conflict' => __('business/ads.builder.conflict'),
        'waitForUpload' => __('Wait for the selected upload to finish connecting, then try again.'),
        'oneVideo' => __('business/ads.review.one_video'), 'oneImage' => __('business/ads.review.one_image'),
        'boostPost' => __('business/ads.form.boost_post'), 'broadAudience' => __('business/ads.review.broad_audience'),
        'frequency' => __('business/ads.review.frequency', ['count' => '__COUNT__']),
        'defaultFrequency' => __('business/ads.review.default_frequency'),
    ],
]))"
    data-campaign-id="{{ $adData->id }}"
    @if($fixedBudget && ($upsertType === 'edit' || $revisionId) && $adData->end_at)
        data-ad-schedule-end="{{ $adData->end_at->copy()->setTimezone(\App\Services\Ad\BangladeshAdBudget::ZONE)->format('Y-m-d\TH:i') }}"
    @endif
    @if($upsertType === 'create')
        data-draft-editor
        data-draft-recovery-key="{{ $adData->user_id }}:{{ $adData->id }}"
        data-draft-mutation="{{ $adData->builder_payload['last_mutation'] ?? '' }}"
        data-draft-save-url="{{ route('business.ads.drafts.update', $adData) }}"
        data-draft-exit-url="{{ $revisionId ? route('business.ads.show', $adData->campaignRevision->ad_id) : route('business.ads.index', ['type' => 'draft']) }}"
    @endif
    x-effect="snapshot(); legacyMediaChanged; observeChanges(); livePreview()"
    x-on:ad-preview-source="livePreview()"
    x-on:popstate.window="restoreStep($event)"
    x-on:ad-native-back="if (visibleStep > 1) navigate('editStep', visibleStep - 1)"
    x-on:ad-edit-duration="navigate('editStep', 4); $nextTick(() => $root.querySelector('[name=&quot;formData.duration_days&quot;]')?.focus())"
    x-on:ad-flush="flushDraft().then($event.detail)"
    x-bind:data-ad-pending="pendingAction"
    x-bind:data-ad-visible-step="visibleStep"
    x-bind:data-ad-dirty="dirty || uploadNeedsPage ? 'true' : 'false'"
    x-on:input="if ($event.isTrusted && ($event.target.name?.startsWith('formData.') || $event.target.name === 'campaignName')) markDirty()"
    x-on:change="if ($event.isTrusted && ($event.target.type === 'file' || ($event.target.name?.startsWith('formData.') || $event.target.name === 'campaignName'))) markDirty()"
    x-on:online.window="if (saveFailed && dirty) { saveAttempts = 0; act('saveDraft'); }"
    x-on:ad-submission-cancelled.window="creativeTransfer = {...creativeTransfer, submitted: false}"
    x-on:ad-creative-state="onTransfer($event.detail)"
    x-on:ad-fallback-preview="onFallbackFile($event.detail)"
    x-on:ad-fallback-progress="onFallbackProgress($event.detail)"
    x-on:ad-validation-focus.window="locateValidation()"
    x-on:ad-confirmation-focus.window="$nextTick(() => $root.querySelector('.ad-confirmation')?.focus())"
    x-on:ad-confirmation-cancelled.window="$nextTick(() => $root.querySelector('[data-ad-review-action]')?.focus())">
    <div class="ad-builder-heading">
        <div class="ad-builder-intro"><p class="ad-eyebrow" x-text="stepLabel.replace('__STEP__', visibleStep)">{{ __('business/ads.builder.step_of', ['step' => $currentStep, 'total' => 6]) }}</p><p class="ad-help">{{ __('business/ads.builder.intro') }}</p></div>
    </div>
    @if($upsertType === 'create')
        @if($revisionId)
            <div class="campaign-save-bar">
                <span>{{ __('Unpublished changes') }}</span>
                <form method="POST" action="{{ route('business.ads.destroy', $adData) }}"
                    x-on:submit="if (!window.confirm(@js(__('Discard these unpublished changes?')))) $event.preventDefault()" data-ad-discard>
                    @csrf
                    <button type="submit" class="ad-button">{{ __('Discard Changes') }}</button>
                </form>
            </div>
        @endif
        <label class="ad-field-label" for="campaign-name">{{ __('Campaign name') }}</label>
        <input class="ad-button" id="campaign-name" name="campaignName" wire:model="campaignName"
            placeholder="{{ $adData->campaign_label }}" maxlength="120">
        <div class="campaign-save-bar">
            <span role="status" x-text="saveStatus"></span>
            <button type="button" class="ad-button" x-show="conflict" x-cloak
                x-on:click="if (window.confirm(@js(__('Reload the latest saved draft?')))) reloadLatest()">{{ __('Reload latest') }}</button>
            <button type="button" class="ad-button" x-show="conflict" x-cloak
                x-on:click="act('saveAsNewDraft')" x-bind:disabled="Boolean(pendingAction)">{{ __('Save as new draft') }}</button>
            <button type="button" class="ad-button" x-show="saveFailed && !conflict" x-cloak x-on:click="act('saveDraft')">{{ __('Retry') }}</button>
            <button type="button" class="ad-button" x-bind:disabled="Boolean(pendingAction || recovery)" x-on:click="act('saveAndExit')">{{ __('Save & Exit') }}</button>
            @if($adData->creative_submitted_at)
                <button type="button" class="ad-button" x-bind:disabled="Boolean(pendingAction) || creativeTransfer.published"
                    x-on:click="act('cancelSubmission')">{{ __('Cancel submission') }}</button>
            @endif
        </div>
    @endif
    <ol class="ad-progress" aria-label="{{ __('business/ads.builder.progress') }}">
        @foreach(__('business/ads.builder.steps') as $number => $step)
            <li>
                <button type="button" x-on:click="if (visibleStep !== {{ $number }}) act('editStep', {{ $number }})"
                    @disabled($number > min(6, $completedStep + 1))
                    x-bind:disabled="{{ $number }} > maxStep"
                    x-bind:aria-current="visibleStep === {{ $number }} ? 'step' : null"
                    @if($currentStep === $number) aria-current="step" @endif>
                    <x-ads.icon :name="$step['icon']" type="line" class="ad-progress-icon" />
                    <span class="ad-progress-label">{{ $step['title'] }}</span>
                    <span x-show="completed >= {{ $number }}" @if($completedStep < $number) style="display:none" @endif>
                        <x-ads.icon name="check-circle" type="line" class="ad-progress-done" />
                        <span class="sr-only">{{ __('business/ads.builder.complete') }}</span>
                    </span>
                </button>
            </li>
        @endforeach
    </ol>
    <div class="ad-notice" x-cloak x-show="recovery" role="status">
        <span>{{ __('This browser has unsaved changes for this draft.') }}</span>
        <button type="button" class="ad-button" x-on:click="applyRecovery()">{{ __('Recover changes') }}</button>
        <button type="button" class="ad-button" x-on:click="discardRecovery()">{{ __('Use server version') }}</button>
    </div>
    <p class="ad-help" x-cloak x-show="storageUnavailable && dirty">{{ __('Draft recovery is unavailable on this browser. Keep this page open until the changes sync.') }}</p>
    <p class="ad-notice" x-cloak x-show="needsCreativeReselection" role="status">{{ __('Select the creative again to restore the local upload.') }}</p>
    <p class="ad-notice ad-error" role="alert" x-show="actionFailed" x-cloak>{{ __('business/ads.builder.action_retry') }}</p>
    @if($savedMessage)<p class="ad-success" role="status" @if($adData->creative_submitted_at) x-show="!creativeTransfer.published && !creativeTransfer.submitted" @endif>{{ $savedMessage }}</p>@endif
    <p x-cloak x-show="creativeTransfer.submitted && !creativeTransfer.published && creativeTransfer.status !== 'failed' && creativeTransfer.status !== 'cancelled'" class="ad-notice" role="status">{{ __('business/ads.builder.preparing_video') }}</p>
    <p x-cloak x-show="creativeTransfer.submitted && ['failed', 'cancelled'].includes(creativeTransfer.status)" class="ad-error" role="alert">{{ __('business/ads.builder.creative_pending_failed') }}</p>
    <p x-cloak x-show="creativeTransfer.published" class="ad-success" role="status">{{ __('business/ads.builder.submitted') }} <a class="ad-policy-link" href="{{ route('business.ads.index') }}">{{ __('business/ads.builder.view_campaigns') }}</a></p>
    <p class="ad-help ad-dirty-status" x-cloak x-show="dirty" x-text="dirty ? @js(__('business/ads.builder.unsaved')) : ''" aria-live="polite"></p>
    <div class="ad-error-summary" role="alert" tabindex="-1" x-show="clientError" x-cloak x-text="clientError"></div>
    <p class="ad-help" role="status" x-show="waitingForCreative" x-cloak>{{ __('business/ads.builder.checking_media') }}</p>
    @if($errors->any())<div class="ad-error-summary" role="alert" tabindex="-1"><strong>{{ __('business/ads.builder.fix_errors') }}</strong><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    <form x-on:submit.prevent="act('nextStep')" novalidate>
        <div class="ad-review-grid" x-bind:class="{ 'is-editing': visibleStep < 6 }">
            <h2 class="ad-review-title" x-show="visibleStep === 6" x-cloak>{{ __('business/ads.builder.review') }}</h2>
            <div class="ad-sections ad-review-summary" x-show="visibleStep < 6">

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
                            <div><h2 tabindex="-1">{{ $step['title'] }}</h2><p>{{ $step['help'] }}</p></div>
                            @if($currentStep !== $number && $number <= $completedStep + 1)
                            <button type="button" class="ad-button ad-edit" x-on:click="act('editStep', {{ $number }})" aria-label="{{ __('business/ads.builder.edit_section', ['section' => $step['title']]) }}"><span class="ad-icon" aria-hidden="true"><x-ui-icon name="edit-03" type="line" /></span>{{ __('business/ads.builder.edit') }}</button>
                            @endif
                        </div>
                        <div x-show="visibleStep === {{ $number }}" @if($currentStep !== $number) style="display:none" @endif class="ad-section-body">
                            @include('livewire.business.ads.steps.' . $number)
                            <div class="ad-step-actions">
                                @if($number > 1)<button type="button" class="ad-button" x-on:click="act('editStep', {{ $number - 1 }})"><x-ads.icon name="arrow-left" type="solid" />{{ __('business/ads.builder.back') }}</button>@endif
                                <button type="submit" class="ad-button ad-primary" x-bind:aria-busy="waitingForCreative">{{ __('business/ads.builder.' . ($number === 5 ? 'review' : 'continue')) }}<span class="ad-icon" aria-hidden="true"><x-ui-icon name="chevron-right" type="line" /></span></button>
                            </div>
                        </div>
                    </section>
                    @endif
                @endforeach
            </div>
            <details class="ad-review-panel ad-review-preview" :open="visibleStep === 6 || previewDesktop"
                x-on:toggle="if (visibleStep === 6) $el.open = true">
                <summary class="ad-field-label">{{ __('Ad preview') }}</summary>
                <x-ads.preview :data="$previewData" :placements="$formData['placement_flags']" :advertiser="$adData->user" remember-placement />
            </details>
            @include('livewire.business.ads.steps.review')
        </div>
    </form>
    <p x-show="slowAction && pendingAction !== 'editStep'" x-cloak class="sr-only" role="status">{{ __('business/ads.builder.working') }}</p>
</div>
