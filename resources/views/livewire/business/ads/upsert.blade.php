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
]), @js(filled($adData->user?->phone)), @js($fixedBudget))"
    x-bind:data-ad-pending="pendingAction"
    x-bind:data-ad-visible-step="visibleStep"
    x-bind:data-ad-dirty="dirty ? 'true' : 'false'"
    x-on:input="if ($event.isTrusted && $event.target.name?.startsWith('formData.')) markDirty()"
    x-on:change="if ($event.isTrusted && ($event.target.type === 'file' || $event.target.name?.startsWith('formData.'))) markDirty()"
    x-on:ad-edit-duration="editDuration()"
    x-on:ad-builder-saved.window="markSaved()"
    x-on:ad-creative-state="onTransfer($event.detail)"
    x-on:ad-step-focus.window="if (pendingStep === null) focusStep()"
    x-on:ad-validation-focus.window="pendingStep = null; queuedStep = null; focusStep(true)"
    x-on:ad-confirmation-focus.window="$nextTick(() => $root.querySelector('.ad-confirmation')?.focus())"
    x-on:ad-confirmation-cancelled.window="$nextTick(() => $root.querySelector('[data-ad-review-action]')?.focus())">
    <div class="ad-builder-heading">
        <div class="ad-builder-intro"><p class="ad-eyebrow" x-text="stepLabel.replace('__STEP__', visibleStep)">{{ __('business/ads.builder.step_of', ['step' => $currentStep, 'total' => 6]) }}</p><p class="ad-help">{{ __('business/ads.builder.intro') }}</p></div>
        @if($upsertType === 'create' && $currentStep < 6)<button type="button" class="ad-button" x-on:click="act('saveDraft')" x-bind:aria-busy="pendingAction === 'saveDraft'" x-bind:data-show-progress="slowAction && pendingAction === 'saveDraft'" x-bind:disabled="Boolean(pendingAction)"><span class="ad-icon" aria-hidden="true"><x-ui-icon name="save-01" type="line" /></span>{{ __('business/ads.builder.save_draft') }}</button>@endif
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
                    @if($completedStep >= $number)
                        <x-ads.icon name="check-circle" type="line" class="ad-progress-done" />
                        <span class="sr-only">{{ __('business/ads.builder.complete') }}</span>
                    @endif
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
    @if($errors->any())<div class="ad-error-summary" role="alert" tabindex="-1"><strong>{{ __('business/ads.builder.fix_errors') }}</strong><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    <form x-on:submit.prevent="act('nextStep')" novalidate>
        <div class="ad-review-layout {{ $currentStep === 6 ? 'is-review' : '' }}">
            <div class="ad-sections">
                @if($currentStep === 6)<h2 class="ad-review-details">{{ __('business/ads.builder.review_details') }}</h2>@endif
                @foreach(__('business/ads.builder.steps') as $number => $step)
                    @if($number < 6)
                    <section class="ad-section" data-ad-step="{{ $number }}"
                        data-saved-creative="{{ $number === 2 && ! $removeMain ? $adMedia->first()?->type->value : '' }}"
                        x-bind:class="{ 'is-current': visibleStep === {{ $number }} }"
                        x-show="visibleStep === {{ $number }} || visibleStep === 6"
                        @if(!in_array($currentStep, [$number, 6], true)) style="display:none" @endif
                        wire:key="ad-step-{{ $number }}">
                        <div class="ad-section-heading">
                            <x-ads.icon :name="$step['icon']" type="line" class="ad-section-icon" />
                            <div><h2 tabindex="-1">{{ $number === 5 && $fixedBudget ? __('business/ads.schedule.title') : $step['title'] }}</h2><p>{{ $fixedBudget && $number === 5 ? __('business/ads.schedule.intro') : ($number === 4 && $fixedBudget ? 'Set your daily budget and choose an audience in Bangladesh.' : $step['help']) }}</p></div>
                            @if($currentStep !== $number && $number <= $completedStep + 1)
                            <button type="button" class="ad-button ad-edit" x-on:click="act('editStep', {{ $number }})" aria-label="{{ __('business/ads.builder.edit_section', ['section' => $step['title']]) }}"><span class="ad-icon" aria-hidden="true"><x-ui-icon name="edit-03" type="line" /></span>{{ __('business/ads.builder.edit') }}</button>
                            @endif
                        </div>
                        <div x-show="visibleStep === {{ $number }}" @if($currentStep !== $number) style="display:none" @endif class="ad-section-body">
                            @include('livewire.business.ads.steps.' . $number)
                            <div class="ad-step-actions">
                                @if($number > 1)<button type="button" class="ad-button" x-on:click="act('editStep', {{ $number - 1 }})"><x-ads.icon name="arrow-left" type="solid" />{{ __('business/ads.builder.back') }}</button>@endif
                                <button type="submit" class="ad-button ad-primary" x-bind:disabled="Boolean(pendingAction) || stepIsBusy({{ $number }})" x-bind:aria-busy="stepIsBusy({{ $number }})" x-bind:data-show-progress="slowAction && stepIsBusy({{ $number }})">{{ __('business/ads.builder.' . ($number === 5 ? 'review' : 'continue')) }}<span class="ad-icon" aria-hidden="true"><x-ui-icon name="chevron-right" type="line" /></span></button>
                            </div>
                        </div>
                        @if($currentStep !== $number && $number <= $completedStep)
                        <p class="ad-step-summary">
                            @switch($number)
                                @case(1) {{ $formData['title'] ?: __('business/ads.form.boost_post') }} · {{ __('business/ads.form.objectives.' . $formData['objective']) }} @break
                                @case(2) {{ $formData['source_type'] === 'post' ? ($selectedSourcePost?->title ?: str($selectedSourcePost?->content)->limit(100)) : __('labels.' . $formData['media_type']) }} @break
                                @case(3) {{ $adData->headline ?: $formData['title'] }} · {{ $formData['cta_text'] }} @break
                                @case(4) @if($fixedBudget) USD {{ $formData['daily_budget'] }} per day · {{ $formData['duration_days'] }} days @else {{ __('business/ads.form.budget') }}: {{ $formData['total_budget'] }} · {{ __('business/ads.form.price_per_view') }}: {{ $formData['price_per_view'] }} @endif @break
                                @case(5) @if($fixedBudget) {{ $formData['schedule_mode'] === 'scheduled' ? $formData['start_date'] . ' ' . $formData['start_time'] : __('business/ads.schedule.automatic') }} · Asia/Dhaka @else {{ $formData['start_at'] ?: __('business/ads.builder.after_approval') }} → {{ $formData['end_at'] ?: __('business/ads.builder.no_end') }} ({{ config('app.timezone', 'UTC') }}) @endif @break
                            @endswitch
                        </p>
                        @endif
                    </section>
                    @endif
                @endforeach
            </div>
            @if($currentStep === 6 && $reviewFingerprint)
                <section class="ad-review-panel" data-ad-step="6" x-show="visibleStep === 6" aria-label="{{ __('business/ads.builder.review') }}">
                    <div class="ad-section-heading">
                        <x-ads.icon name="eye" type="line" class="ad-section-icon" />
                        <div>
                            <h2 tabindex="-1">{{ __('business/ads.builder.review') }}</h2>
                            <p>{{ __('business/ads.builder.review_help') }}</p>
                        </div>
                    </div>
                    @if($fixedBudget)
                        <div x-data="adSchedule">@include('livewire.business.ads.steps.schedule-summary')</div>
                        @include('livewire.business.ads.steps.budget-summary')
                    @endif
                    <x-ads.preview :data="$previewData" :placements="$formData['placement_flags']" :advertiser="$adData->user" />
                    @if(data_get($previewData, 'native_message'))
                        <section class="ad-panel space-y-3">
                            <h3 class="font-semibold">{{ __('Messenger preview') }}</h3>
                            @if(filled(data_get($previewData, 'message_greeting')))
                                <p class="whitespace-pre-wrap break-words">{{ $previewData['message_greeting'] }}</p>
                            @endif
                            @php($chatThumbnail = data_get($previewData, 'thumbnail_url') ?: (data_get($previewData, 'media_type') === 'image' ? data_get($previewData, 'media_url') : null))
                            <div class="flex items-start gap-3">
                                @if($chatThumbnail)
                                    <img src="{{ $chatThumbnail }}" alt="" class="size-16 shrink-0 rounded-lg object-cover">
                                @endif
                                <div class="min-w-0 break-words">
                                    <strong>{{ $previewData['headline'] }}</strong>
                                    <p>{{ \Illuminate\Support\Str::limit(strip_tags($previewData['primary_text']), 240) }}</p>
                                    <span class="text-lab-sc">{{ $previewData['message_card_source'] === 'post' ? __('View post') : __('View ad') }}</span>
                                </div>
                            </div>
                        </section>
                    @endif
                    <p class="ad-success" x-show="$wire.formData.source_type === 'post' || !creativeTransfer.id || creativeTransfer.status === 'ready'"><span class="ad-icon" aria-hidden="true"><x-ui-icon name="check-circle" type="line" /></span>{{ __('business/ads.builder.ready') }}</p>
                    <p class="ad-help" x-cloak x-show="$wire.formData.source_type === 'creative' && creativeTransfer.id && ['uploading', 'processing'].includes(creativeTransfer.status)">
                        {{ __('business/ads.builder.creative_review_pending') }}
                    </p>
                </section>
            @endif
        </div>
        @if($currentStep === 6 && $reviewFingerprint)
            <footer class="ad-action-footer" x-show="visibleStep === 6">
                <div><p class="ad-help">{{ __('business/ads.builder.' . ($upsertType === 'create' ? 'approval_help' : 'edit_help')) }}</p><a class="ad-policy-link" href="{{ asset(config('ads.document_links.advertising_guide')) }}" target="_blank" rel="noopener">{{ __('business/ads.form.tos_agreement_link') }}</a></div>
                @if($confirming)
                    <div class="ad-confirmation" tabindex="-1" role="group" aria-labelledby="ad-confirmation-title">
                        <div class="ad-section-heading">
                            <x-ads.icon name="check-circle" type="line" class="ad-section-icon" />
                            <div>
                                <h2 id="ad-confirmation-title">{{ __('business/ads.builder.confirm_title') }}</h2>
                                <p>{{ __('business/ads.builder.confirm_help') }}</p>
                            </div>
                        </div>
                        <div class="ad-footer-buttons">
                            <button type="button" class="ad-button" x-on:click="act('cancelConfirmation')" x-bind:disabled="Boolean(pendingAction)" x-bind:aria-busy="pendingAction === 'cancelConfirmation'" x-bind:data-show-progress="slowAction && pendingAction === 'cancelConfirmation'"><x-ads.icon name="x-close" type="line" />{{ __('business/ads.form.cancel_button') }}</button>
                            <button type="button" class="ad-button ad-primary" x-on:click="act('confirmSave')" x-bind:disabled="Boolean(pendingAction)" x-bind:aria-busy="pendingAction === 'confirmSave'" x-bind:data-show-progress="slowAction && pendingAction === 'confirmSave'"><span class="ad-icon" aria-hidden="true"><x-ads.icon name="send-01" type="line" /></span>{{ __('business/ads.builder.' . ($upsertType === 'create' ? 'confirm_publish' : 'confirm_save')) }}</button>
                        </div>
                    </div>
                @else
                    <div class="ad-footer-buttons">
                        <button type="button" class="ad-button" x-on:click="act('editStep', 5)"><x-ads.icon name="arrow-left" type="solid" />{{ __('business/ads.builder.back') }}</button>
                        @if($upsertType === 'create')<button type="button" class="ad-button" x-on:click="act('saveDraft')" x-bind:aria-busy="pendingAction === 'saveDraft'" x-bind:data-show-progress="slowAction && pendingAction === 'saveDraft'" x-bind:disabled="Boolean(pendingAction)"><span class="ad-icon" aria-hidden="true"><x-ui-icon name="save-01" type="line" /></span>{{ __('business/ads.builder.save_draft') }}</button>@endif
                        <button type="button" class="ad-button ad-primary" x-on:click="act('requestConfirmation')" x-bind:disabled="Boolean(pendingAction || creativeTransfer.published || (creativeTransfer.submitted && !['failed', 'cancelled'].includes(creativeTransfer.status)))" x-bind:aria-busy="pendingAction === 'requestConfirmation'" x-bind:data-show-progress="slowAction && pendingAction === 'requestConfirmation'" data-ad-review-action><span class="ad-icon" aria-hidden="true"><x-ui-icon name="send-01" type="line" /></span>{{ __('business/ads.builder.' . ($upsertType === 'create' ? 'publish' : 'save_changes')) }}</button>
                    </div>
                @endif
            </footer>
        @endif
    </form>
    <p x-show="slowAction && pendingAction !== 'editStep'" x-cloak class="sr-only" role="status">{{ __('business/ads.builder.working') }}</p>
</div>
