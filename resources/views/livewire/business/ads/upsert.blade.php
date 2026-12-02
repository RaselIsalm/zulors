<div class="business-ad-builder" data-ad-builder x-data="{
    pendingEdit: false,
    baseline: null,
    init() { this.baseline = this.snapshot(); },
    snapshot() {
        const values = Object.entries(this.$wire.formData).map(([key, value]) => [
            key, Array.isArray(value) ? [...value].sort() : String(value ?? ''),
        ]);
        return JSON.stringify([values, this.$wire.creative, this.$wire.reelsCreative, this.$wire.removeMain, this.$wire.removeReels]);
    },
    get dirty() { return this.pendingEdit || this.baseline !== this.snapshot(); },
    markDirty() { this.pendingEdit = true; },
    markSaved() {
        this.pendingEdit = false;
        this.$nextTick(() => { this.baseline = this.snapshot(); });
    },
    focusStep(errors = false) {
        this.$nextTick(() => requestAnimationFrame(() => {
            const target = errors ? this.$root.querySelector('[aria-invalid=true], .ad-error') : this.$root.querySelector('[data-current-step]');
            if (target) { target.setAttribute('tabindex', '-1'); target.focus({ preventScroll: true }); target.scrollIntoView({ block: 'center', behavior: 'instant' }); }
        }));
    }
}"
    x-bind:data-ad-dirty="dirty ? 'true' : 'false'"
    x-on:input="if ($event.isTrusted && $event.target.name?.startsWith('formData.')) markDirty()"
    x-on:change="if ($event.isTrusted && ($event.target.type === 'file' || $event.target.name?.startsWith('formData.'))) markDirty()"
    x-on:ad-builder-saved.window="markSaved()"
    x-on:ad-step-focus.window="focusStep()"
    x-on:ad-validation-focus.window="focusStep(true)"
    x-on:ad-confirmation-focus.window="$nextTick(() => $root.querySelector('.ad-confirmation')?.focus())"
    x-on:ad-confirmation-cancelled.window="$nextTick(() => $root.querySelector('[data-ad-review-action]')?.focus())">
    <div class="ad-builder-heading">
        <div><p class="ad-eyebrow">{{ __('business/ads.builder.step_of', ['step' => $currentStep, 'total' => 6]) }}</p><p class="ad-help">{{ __('business/ads.builder.intro') }}</p></div>
        @if($upsertType === 'create' && $currentStep < 6)<button type="button" class="ad-button" wire:click="saveDraft" wire:loading.attr="disabled"><span class="ad-icon" aria-hidden="true"><x-ui-icon name="save-01" type="line" /></span>{{ __('business/ads.builder.save_draft') }}</button>@endif
    </div>
    <ol class="ad-progress" aria-label="{{ __('business/ads.builder.progress') }}">
        @foreach(__('business/ads.builder.steps') as $number => $step)
            <li><button type="button" wire:click="editStep({{ $number }})" @disabled($number > min(5, $completedStep + 1)) @if($currentStep === $number) aria-current="step" @endif>
                <span class="ad-step-number">@if($completedStep >= $number)<span class="ad-icon" aria-hidden="true"><x-ui-icon name="check-circle" type="line" /></span>@else{{ $number }}@endif</span>
                <span>{{ $step['title'] }}</span><span class="sr-only">{{ $completedStep >= $number ? __('business/ads.builder.complete') : '' }}</span>
            </button></li>
        @endforeach
    </ol>
    @if($savedMessage)<p class="ad-success" role="status">{{ $savedMessage }}</p>@endif
    <p class="ad-help ad-dirty-status" x-text="dirty ? @js(__('business/ads.builder.unsaved')) : ''" aria-live="polite"></p>
    @if($errors->any())<div class="ad-error-summary" role="alert" tabindex="-1"><strong>{{ __('business/ads.builder.fix_errors') }}</strong><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    <form wire:submit="nextStep" novalidate>
        <div class="ad-review-layout {{ $currentStep === 6 ? 'is-review' : '' }}">
            <div class="ad-sections">
                @foreach(__('business/ads.builder.steps') as $number => $step)
                    @if($number < 6)
                    <section class="ad-section {{ $currentStep === $number ? 'is-current' : '' }}" wire:key="ad-step-{{ $number }}">
                        <div class="ad-section-heading">
                            <span class="ad-section-icon" aria-hidden="true"><x-ui-icon :name="$step['icon']" type="line" /></span>
                            <div><h2 @if($currentStep === $number) data-current-step tabindex="-1" @endif>{{ $number }}. {{ $step['title'] }}</h2><p>{{ $step['help'] }}</p></div>
                            @if($currentStep !== $number && $number <= $completedStep + 1)
                            <button type="button" class="ad-button ad-edit" wire:click="editStep({{ $number }})" aria-label="{{ __('business/ads.builder.edit_section', ['section' => $step['title']]) }}"><span class="ad-icon" aria-hidden="true"><x-ui-icon name="edit-03" type="line" /></span>{{ __('business/ads.builder.edit') }}</button>
                            @endif
                        </div>
                        <div x-show="$wire.currentStep === {{ $number }}" @if($currentStep !== $number) style="display:none" @endif class="ad-section-body">
                            @include('livewire.business.ads.steps.' . $number)
                            <div class="ad-step-actions">
                                @if($number > 1)<button type="button" class="ad-button" wire:click="editStep({{ $number - 1 }})">{{ __('business/ads.builder.back') }}</button>@endif
                                <button type="submit" class="ad-button ad-primary" wire:loading.attr="disabled">{{ __('business/ads.builder.' . ($number === 5 ? 'review' : 'continue')) }}<span class="ad-icon" aria-hidden="true"><x-ui-icon name="chevron-right" type="line" /></span></button>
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
                <section class="ad-review-panel" aria-label="{{ __('business/ads.builder.review') }}">
                    <h2 data-current-step tabindex="-1">6. {{ __('business/ads.builder.review') }}</h2><p class="ad-help">{{ __('business/ads.builder.review_help') }}</p>
                    <x-ads.preview :data="$previewData" :placements="$formData['placement_flags']" :advertiser="$adData->user" />
                    <p class="ad-success"><span class="ad-icon" aria-hidden="true"><x-ui-icon name="check-circle" type="line" /></span>{{ __('business/ads.builder.ready') }}</p>
                </section>
            @endif
        </div>
        @if($currentStep === 6 && $reviewFingerprint)
            <footer class="ad-action-footer">
                <div><p class="ad-help">{{ __('business/ads.builder.' . ($upsertType === 'create' ? 'approval_help' : 'edit_help')) }}</p><a class="ad-policy-link" href="{{ asset(config('ads.document_links.advertising_guide')) }}" target="_blank" rel="noopener">{{ __('business/ads.form.tos_agreement_link') }}</a></div>
                @if($confirming)
                    <div class="ad-confirmation" tabindex="-1" role="group" aria-label="{{ __('business/ads.builder.confirm_title') }}">
                        <strong>{{ __('business/ads.builder.confirm_title') }}</strong><p>{{ __('business/ads.builder.confirm_help') }}</p>
                        <button type="button" class="ad-button" wire:click="cancelConfirmation">{{ __('business/ads.form.cancel_button') }}</button>
                        <button type="button" class="ad-button ad-primary" wire:click="confirmSave" wire:loading.attr="disabled">{{ __('business/ads.builder.' . ($upsertType === 'create' ? 'confirm_publish' : 'confirm_save')) }}</button>
                    </div>
                @else
                    <div class="ad-footer-buttons">
                        <button type="button" class="ad-button" wire:click="editStep(5)">{{ __('business/ads.builder.back') }}</button>
                        @if($upsertType === 'create')<button type="button" class="ad-button" wire:click="saveDraft" wire:loading.attr="disabled"><span class="ad-icon" aria-hidden="true"><x-ui-icon name="save-01" type="line" /></span>{{ __('business/ads.builder.save_draft') }}</button>@endif
                        <button type="button" class="ad-button ad-primary" wire:click="requestConfirmation" data-ad-review-action wire:loading.attr="disabled"><span class="ad-icon" aria-hidden="true"><x-ui-icon name="send-01" type="line" /></span>{{ __('business/ads.builder.' . ($upsertType === 'create' ? 'publish' : 'save_changes')) }}</button>
                    </div>
                @endif
            </footer>
        @endif
    </form>
    <p wire:loading.delay wire:target="nextStep,saveDraft,confirmSave,requestConfirmation" class="ad-notice" role="status">{{ __('business/ads.builder.working') }}</p>
</div>
