<div class="business-ad-builder" data-ad-builder x-data="{
    pendingEdit: false,
    baseline: null,
    pendingAction: '',
    actionFailed: false,
    pendingStep: null,
    creativeTransfer: {},
    get visibleStep() { return this.pendingStep ?? this.$wire.currentStep; },
    async act(action, step = null) {
        if (this.pendingAction || (this.$wire.formData.source_type === 'creative' && this.creativeTransfer.phase === 'starting') || this.creativeTransfer.published) return;
        if (this.creativeTransfer.submitted && !['failed', 'cancelled'].includes(this.creativeTransfer.status)
            && (action === 'requestConfirmation' || action === 'confirmSave')) return;
        this.actionFailed = false;
        this.pendingAction = action;
        this.pendingStep = step;
        if (step !== null) this.focusStep();
        try {
            await this.$wire.$call(action, ...(step === null ? [] : [step]));
        } catch {
            this.actionFailed = true;
        } finally {
            this.pendingStep = null;
            this.pendingAction = '';
        }
    },
    init() { this.baseline = this.snapshot(); },
    snapshot() {
        const values = Object.entries(this.$wire.formData).map(([key, value]) => [
            key, Array.isArray(value) ? [...value].sort() : String(value ?? ''),
        ]);
        return JSON.stringify([values, this.$wire.creative, this.$wire.reelsCreative, this.$wire.directCreativeId, this.$wire.removeMain, this.$wire.removeReels]);
    },
    get dirty() { return this.pendingEdit || this.baseline !== this.snapshot(); },
    markDirty() { this.pendingEdit = true; },
    markSaved() {
        this.pendingEdit = false;
        this.$nextTick(() => { this.baseline = this.snapshot(); });
    },
    focusStep(errors = false) {
        this.$nextTick(() => requestAnimationFrame(() => {
            const section = this.$root.querySelector('[data-ad-step=&quot;' + this.visibleStep + '&quot;]');
            const heading = section?.querySelector('h2');
            const target = errors
                ? section?.querySelector('[aria-invalid=true]') ?? this.$root.querySelector('.ad-error-summary') ?? heading
                : heading;
            if (!target) return;
            target.focus({ preventScroll: true });
            const box = target.getBoundingClientRect();
            const header = [...document.querySelectorAll('.business-mobile-topbar, body > main > header')]
                .find(element => element.getClientRects().length);
            const clearance = Math.max(80, header?.getBoundingClientRect().bottom ?? 0) + 12;
            if (box.top < clearance || box.bottom > window.innerHeight - 90) {
                target.scrollIntoView({
                    block: 'start',
                    behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'auto'
                });
            }
        }));
    }
}"
    x-bind:data-ad-pending="pendingAction"
    x-bind:data-ad-dirty="dirty ? 'true' : 'false'"
    x-on:input="if ($event.isTrusted && $event.target.name?.startsWith('formData.')) markDirty()"
    x-on:change="if ($event.isTrusted && ($event.target.type === 'file' || $event.target.name?.startsWith('formData.'))) markDirty()"
    x-on:ad-builder-saved.window="markSaved()"
    x-on:ad-creative-state="creativeTransfer = $event.detail"
    x-on:ad-step-focus.window="focusStep()"
    x-on:ad-validation-focus.window="focusStep(true)"
    x-on:ad-confirmation-focus.window="$nextTick(() => $root.querySelector('.ad-confirmation')?.focus())"
    x-on:ad-confirmation-cancelled.window="$nextTick(() => $root.querySelector('[data-ad-review-action]')?.focus())">
    <div class="ad-builder-heading">
        <div class="ad-builder-intro"><p class="ad-eyebrow">{{ __('business/ads.builder.step_of', ['step' => $currentStep, 'total' => 6]) }}</p><p class="ad-help">{{ __('business/ads.builder.intro') }}</p></div>
        @if($upsertType === 'create' && $currentStep < 6)<button type="button" class="ad-button" x-on:click="act('saveDraft')" x-bind:aria-busy="pendingAction === 'saveDraft'" x-bind:disabled="Boolean(pendingAction)"><span class="ad-icon" aria-hidden="true"><x-ui-icon name="save-01" type="line" /></span>{{ __('business/ads.builder.save_draft') }}</button>@endif
    </div>
    <ol class="ad-progress" aria-label="{{ __('business/ads.builder.progress') }}">
        @foreach(__('business/ads.builder.steps') as $number => $step)
            <li>
                <button type="button" x-on:click="if (visibleStep !== {{ $number }}) act('editStep', {{ $number }})"
                    @disabled($number > min(5, $completedStep + 1))
                    x-bind:aria-current="visibleStep === {{ $number }} ? 'step' : null"
                    @if($currentStep === $number) aria-current="step" @endif>
                    <x-ads.icon :name="$step['icon']" type="line" class="ad-progress-icon" />
                    <span class="ad-progress-label">{{ $step['title'] }}</span>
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
    @if($errors->any())<div class="ad-error-summary" role="alert" tabindex="-1"><strong>{{ __('business/ads.builder.fix_errors') }}</strong><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    <form x-on:submit.prevent="act('nextStep')" novalidate>
        <div class="ad-review-layout {{ $currentStep === 6 ? 'is-review' : '' }}">
            <div class="ad-sections">
                @if($currentStep === 6)<h2 class="ad-review-details">{{ __('business/ads.builder.review_details') }}</h2>@endif
                @foreach(__('business/ads.builder.steps') as $number => $step)
                    @if($number < 6)
                    <section class="ad-section" data-ad-step="{{ $number }}"
                        x-bind:class="{ 'is-current': visibleStep === {{ $number }} }"
                        x-show="visibleStep === {{ $number }} || visibleStep === 6"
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
                                <button type="submit" class="ad-button ad-primary" x-bind:disabled="Boolean(pendingAction)" x-bind:aria-busy="pendingAction === 'nextStep'">{{ __('business/ads.builder.' . ($number === 5 ? 'review' : 'continue')) }}<span class="ad-icon" aria-hidden="true"><x-ui-icon name="chevron-right" type="line" /></span></button>
                            </div>
                        </div>
                        @if($currentStep !== $number && $number <= $completedStep)
                        <p class="ad-step-summary">
                            @switch($number)
                                @case(1) {{ $formData['title'] ?: __('business/ads.form.boost_post') }} · {{ __('business/ads.form.objectives.' . $formData['objective']) }} @break
                                @case(2) {{ $formData['source_type'] === 'post' ? ($selectedSourcePost?->title ?: str($selectedSourcePost?->content)->limit(100)) : __('labels.' . $formData['media_type']) }} @break
                                @case(3) {{ $formData['headline'] ?: $formData['title'] }} · {{ $formData['cta_text'] }} @break
                                @case(4) {{ __('business/ads.form.budget') }}: {{ $formData['total_budget'] }} · {{ __('business/ads.form.price_per_view') }}: {{ $formData['price_per_view'] }} @break
                                @case(5) {{ $formData['start_at'] ?: __('business/ads.builder.after_approval') }} → {{ $formData['end_at'] ?: __('business/ads.builder.no_end') }} ({{ config('app.timezone', 'UTC') }}) @break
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
                    <x-ads.preview :data="$previewData" :placements="$formData['placement_flags']" :advertiser="$adData->user" />
                    <p class="ad-success" x-show="!creativeTransfer.id || creativeTransfer.status === 'ready'"><span class="ad-icon" aria-hidden="true"><x-ui-icon name="check-circle" type="line" /></span>{{ __('business/ads.builder.ready') }}</p>
                    <p class="ad-help" x-cloak x-show="creativeTransfer.id && ['uploading', 'processing'].includes(creativeTransfer.status)">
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
                            <button type="button" class="ad-button" x-on:click="act('cancelConfirmation')" x-bind:disabled="Boolean(pendingAction)" x-bind:aria-busy="pendingAction === 'cancelConfirmation'"><x-ads.icon name="x-close" type="line" />{{ __('business/ads.form.cancel_button') }}</button>
                            <button type="button" class="ad-button ad-primary" x-on:click="act('confirmSave')" x-bind:disabled="Boolean(pendingAction)" x-bind:aria-busy="pendingAction === 'confirmSave'"><x-ads.icon name="send-01" type="line" />{{ __('business/ads.builder.' . ($upsertType === 'create' ? 'confirm_publish' : 'confirm_save')) }}</button>
                        </div>
                    </div>
                @else
                    <div class="ad-footer-buttons">
                        <button type="button" class="ad-button" x-on:click="act('editStep', 5)"><x-ads.icon name="arrow-left" type="solid" />{{ __('business/ads.builder.back') }}</button>
                        @if($upsertType === 'create')<button type="button" class="ad-button" x-on:click="act('saveDraft')" x-bind:aria-busy="pendingAction === 'saveDraft'" x-bind:disabled="Boolean(pendingAction)"><span class="ad-icon" aria-hidden="true"><x-ui-icon name="save-01" type="line" /></span>{{ __('business/ads.builder.save_draft') }}</button>@endif
                        <button type="button" class="ad-button ad-primary" x-on:click="act('requestConfirmation')" x-bind:disabled="Boolean(pendingAction || creativeTransfer.published || (creativeTransfer.submitted && !['failed', 'cancelled'].includes(creativeTransfer.status)))" x-bind:aria-busy="pendingAction === 'requestConfirmation'" data-ad-review-action><span class="ad-icon" aria-hidden="true"><x-ui-icon name="send-01" type="line" /></span>{{ __('business/ads.builder.' . ($upsertType === 'create' ? 'publish' : 'save_changes')) }}</button>
                    </div>
                @endif
            </footer>
        @endif
    </form>
    <p x-show="pendingAction && pendingAction !== 'editStep'" x-cloak class="sr-only" role="status">{{ __('business/ads.builder.working') }}</p>
</div>
