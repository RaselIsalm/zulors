<div class="business-ad-builder" data-ad-builder x-data="adBuilder(@js(filled($adData->user?->phone)), @js([
    'steps' => \App\Services\Ad\AdBuilderPersistence::STEP_FIELDS,
    'ctas' => __('business/ads.builder.ctas'),
    'objectives' => collect(__('business/ads.form.objectives'))->reject(fn($label,$key)=>$key === 'engagement' && !config('campaign_delivery.enabled') && ($formData['objective'] ?? '') !== 'engagement')->all(),
    'sources' => [
        'creative' => __('business/ads.form.create_new_ad'),
        'post' => __('business/ads.form.boost_post'),
        'product' => __('Promote product'),
    ],
    'placements' => collect(\App\Services\Ad\AdDeliveryService::placements())->mapWithKeys(fn ($item) => [$item => __('business/ads.form.'.$item)]),
    'categories' => __('business/ads.form.target_categories'),
    'fixedBudget' => $fixedBudget,
    'schedule' => [
        'afterApproval' => __('business/ads.review.after_approval_and_funding'),
        'noEnd' => __('business/ads.builder.no_end'),
        'days' => __('days'),
    ],
    'currency' => config('app.default_currency') ?: 'USD',
    'urlLimit' => config('ads.ad.validation.target_url.max'),
    'destinationIcons' => collect(array_keys(__('business/ads.form.destinations')))->mapWithKeys(fn ($item) => [$item => \App\Services\Ad\AdDestinationResolver::icon($item)]),
    'messages' => [
        'saving' => __('Saving…'), 'unsaved' => __('Unsaved changes'), 'saved' => __('Saved · __TIME__'), 'failed' => __('Could not save'),
        'offline' => __('Offline · changes kept on this device'),
        'conflict' => __('business/ads.builder.conflict'),
        'sessionExpired' => __('Your session expired. Sign in again to save your changes.'),
        'serverFailure' => __('The server could not save this draft. Try again.'),
        'creativesPending' => __('Wait for every retained creative to finish, or remove the unfinished file.'),
        'registrationPending' => __('A creative is still connecting. Try saving again in a moment.'),
        'reelsRequired' => __('business/ads.builder.reels_required'),
        'oneVideo' => __('business/ads.review.one_video'), 'oneImage' => __('business/ads.review.one_image'),
        'boostPost' => __('business/ads.form.boost_post'), 'broadAudience' => __('business/ads.review.broad_audience'),
        'frequency' => __('business/ads.review.frequency', ['count' => '__COUNT__']),
        'defaultFrequency' => __('business/ads.review.default_frequency'),
    ],
]))"
    data-ad-upsert-type="{{ $upsertType }}"
    @if($fixedBudget && ($upsertType === 'edit' || $revisionId) && $adData->end_at)
        data-ad-schedule-end="{{ $adData->end_at->copy()->setTimezone(\App\Services\Ad\BangladeshAdBudget::ZONE)->format('Y-m-d\TH:i') }}"
    @endif
    @if($upsertType === 'create')
        data-draft-editor
        @if(config('ads.campaign_draft_writes_enabled') && ! $adData->creative_submitted_at)
            data-draft-recovery="zulors:draft:{{ $adData->user_id }}:{{ $adData->id ?: $editorToken }}"
        @else
            data-draft-recovery="zulors:campaign-recovery:{{ $adData->user_id }}:{{ $adData->id ?: $editorToken }}"
            data-draft-recovery-only
        @endif
        @unless($adData->exists)
            data-draft-start-url="{{ route('business.ads.create', ['draft_session' => $editorToken]) }}"
        @endunless
        data-saved-at="{{ $adData->last_edited_at?->toISOString() }}"
        data-draft-exit-url="{{ $revisionId ? route('business.ads.show', $adData->campaignRevision->ad_id) : route('business.ads.index', ['type' => 'draft']) }}"
    @endif
    @if($upsertType === 'edit')
        data-draft-recovery="zulors:campaign-recovery:{{ $adData->user_id }}:{{ $adData->id }}"
        data-draft-recovery-only
    @endif
    x-effect="queueAutosave()"
    x-on:offline.window="offline = true"
    x-on:online.window="offline = false; if (!conflict) saveFailed = false; queueAutosave()"
    x-on:ad-preview-source="livePreview()"
    x-bind:data-ad-pending="pendingAction"
    x-bind:data-ad-active-section="activeSection"
    x-bind:style="{ '--ad-section-direction': sectionTransitionDirection }"
    x-bind:data-ad-dirty="!allowSubmissionRedirect && (dirty || uploadNeedsPage) ? 'true' : 'false'"
    x-on:input="if ($event.isTrusted && ($event.target.name?.startsWith('formData.') || $event.target.name === 'campaignName')) markDirty()"
    x-on:change="if ($event.isTrusted && ($event.target.type === 'file' || ($event.target.name?.startsWith('formData.') || $event.target.name === 'campaignName'))) markDirty()"
    x-on:ad-submission-cancelled.window="creativeTransfer = {...creativeTransfer, submitted: false}"
    x-on:ad-publication-saved.window="clearRecovery()"
    x-on:ad-creative-state="onTransfer($event.detail)"
    x-on:ad-campaign-creatives="onCampaignCreatives($event.detail)"
    x-on:ad-creative-change="markDirty()"
    x-on:ad-fallback-preview="onFallbackFile($event.detail)"
    x-on:ad-fallback-progress="onFallbackProgress($event.detail)"
    x-on:ad-validation-focus="locateValidation($event.detail.field)"
    x-on:ad-confirmation-focus="$nextTick(() => scrollToControl($root.querySelector('.ad-confirmation')))"
    x-on:ad-confirmation-cancelled="$nextTick(() => scrollToControl($root.querySelector('[data-ad-review-action]')))">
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
            <button type="button" class="ad-button" x-bind:disabled="saving || Boolean(pendingAction) || conflict || (lastSaved && !dirty)"
                x-bind:aria-busy="saving" x-on:click="act('saveDraft')"><x-ads.icon name="save-01" type="line" />{{ __('Save Draft') }}</button>
            <button type="button" class="ad-button" x-bind:disabled="saving || Boolean(pendingAction) || conflict" x-on:click="act('saveAndExit')">{{ __('Save & Exit') }}</button>
            <a class="ad-button" href="{{ route('business.ads.index', ['type' => 'draft']) }}">{{ __('Saved Drafts') }}</a>
            @if($adData->creative_submitted_at)
                <button type="button" class="ad-button" x-bind:disabled="Boolean(pendingAction) || creativeTransfer.published"
                    x-on:click="act('cancelSubmission')">{{ __('Cancel submission') }}</button>
            @endif
        </div>
    @endif
    <nav class="ad-section-nav" aria-label="{{ __('business/ads.builder.sections') }}">
        <ul class="ad-progress">
            @foreach(__('business/ads.builder.steps') as $number => $step)
                <li>
                    <button type="button" x-on:click="goToSection({{ $number }})"
                        x-bind:aria-current="activeSection === {{ $number }} ? 'location' : null">
                        <x-ads.icon :name="$step['icon']" type="line" class="ad-progress-icon" />
                        <span class="ad-progress-label">{{ $step['title'] }}</span>
                    </button>
                </li>
            @endforeach
        </ul>
    </nav>
    <p class="ad-notice ad-error" role="alert" tabindex="-1" x-show="actionFailed" x-cloak>{{ __('business/ads.builder.action_retry') }}</p>
    <p class="ad-notice ad-error" role="alert" x-show="navigationError" x-text="navigationErrorMessage" x-cloak></p>
    @if($savedMessage)<p class="ad-success" role="status" @if($adData->creative_submitted_at) x-show="!creativeTransfer.published && !creativeTransfer.submitted" @endif>{{ $savedMessage }}</p>@endif
    <p x-cloak x-show="creativeTransfer.submitted && !creativeTransfer.published && creativeTransfer.status !== 'failed' && creativeTransfer.status !== 'cancelled'" class="ad-notice" role="status">{{ __('business/ads.builder.preparing_video') }}</p>
    <p x-cloak x-show="creativeTransfer.submitted && ['failed', 'cancelled'].includes(creativeTransfer.status)" class="ad-error" role="alert">{{ __('business/ads.builder.creative_pending_failed') }}</p>
    <p x-cloak x-show="creativeTransfer.published" class="ad-success" role="status">{{ __('business/ads.builder.submitted') }} <a class="ad-policy-link" href="{{ route('business.ads.index') }}">{{ __('business/ads.builder.view_campaigns') }}</a></p>
    @if($errors->any())
        <div class="ad-error-summary" role="alert" tabindex="-1">
            <strong>{{ __('business/ads.builder.fix_errors') }}</strong>
            <ul>
                @foreach($errors->getMessages() as $field => $messages)
                    @foreach($messages as $message)
                        <li><button type="button" class="ad-policy-link" x-on:click="goToIssue(@js($field))">{{ $message }}</button></li>
                    @endforeach
                @endforeach
            </ul>
        </div>
    @endif
    <button type="button" class="ad-placement-preview-trigger" aria-haspopup="dialog" x-on:click="openPreview($el)">
        <x-ads.icon name="eye" type="line" />
        {{ __('View ad preview') }}
    </button>
    <form x-on:submit.prevent novalidate>
        <div class="ad-review-grid">
            <dialog x-ref="previewDialog" class="ad-review-panel ad-review-preview" aria-labelledby="ad-placement-preview-title"
                wire:ignore.self x-effect="livePreview()" x-on:close="finishPreview()">
                <div class="ad-placement-preview-heading">
                    <h2 id="ad-placement-preview-title" class="ad-field-label">{{ __('Ad preview') }}</h2>
                    <button type="button" class="ad-button ad-placement-preview-close" x-on:click="$refs.previewDialog.close()" autofocus>{{ __('Close') }}</button>
                </div>
                <x-ads.preview :data="$previewData" :placements="$formData['placement_flags']" :advertiser="$adData->user" remember-placement />
            </dialog>
            <div class="ad-sections ad-review-summary">
                @foreach(array_slice(__('business/ads.builder.steps'), 0, 5, true) as $number => $step)
                    <section class="ad-section" data-ad-step="{{ $number }}" aria-labelledby="ad-step-title-{{ $number }}"
                        wire:key="ad-step-{{ $number }}" x-show="activeSection === {{ $number }}"
                        x-transition:enter="ad-section-transition" x-transition:enter-start="ad-section-enter-start"
                        x-transition:enter-end="ad-section-enter-end" x-transition:leave="ad-section-transition"
                        x-transition:leave-start="ad-section-leave-start" x-transition:leave-end="ad-section-leave-end" x-cloak>
                        <div class="ad-section-heading">
                            <x-ads.icon :name="$step['icon']" type="line" class="ad-section-icon" />
                            <div><h2 id="ad-step-title-{{ $number }}" tabindex="-1">{{ $step['title'] }}</h2><p>{{ $step['help'] }}</p></div>
                        </div>
                        <div class="ad-section-body">
                            @include('livewire.business.ads.steps.' . $number)
                            <div class="ad-step-actions">
                                @if($number > 1)
                                    <button type="button" class="ad-button" x-on:click="goToSection({{ $number - 1 }})">{{ __('business/ads.builder.back') }}</button>
                                @endif
                                <button type="button" class="ad-button ad-primary" x-on:click="goToSection({{ $number + 1 }})">{{ __('business/ads.builder.continue') }}</button>
                            </div>
                        </div>
                    </section>
                @endforeach
                @include('livewire.business.ads.steps.review')
            </div>
        </div>
    </form>
    <p x-show="slowAction" x-cloak class="sr-only" role="status">{{ __('business/ads.builder.working') }}</p>
</div>
