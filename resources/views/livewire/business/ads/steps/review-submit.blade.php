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
                <button type="button" class="ad-button ad-primary" x-on:click="act('confirmSave')" x-bind:disabled="Boolean(pendingAction)" x-bind:aria-busy="pendingAction === 'confirmSave'" x-bind:data-show-progress="slowAction && pendingAction === 'confirmSave'"><span class="ad-icon" aria-hidden="true"><x-ads.icon name="send-01" type="line" /></span>{{ __('business/ads.builder.' . ($upsertType === 'create' ? 'confirm_review' : 'confirm_save')) }}</button>
            </div>
        </div>
    @else
        <div class="ad-footer-buttons">
            <button type="button" class="ad-button" x-on:click="act('editStep', 5)"><x-ads.icon name="arrow-left" type="solid" />{{ __('business/ads.builder.back') }}</button>
            @if($upsertType === 'create')<button type="button" class="ad-button" x-on:click="act('saveDraft')" x-bind:aria-busy="pendingAction === 'saveDraft'" x-bind:data-show-progress="slowAction && pendingAction === 'saveDraft'" x-bind:disabled="Boolean(pendingAction)"><span class="ad-icon" aria-hidden="true"><x-ui-icon name="save-01" type="line" /></span>{{ __('business/ads.builder.save_draft') }}</button>@endif
            <button type="button" class="ad-button ad-primary" x-on:click="act('requestConfirmation')" x-bind:disabled="Boolean(pendingAction || creativeTransfer.published || (creativeTransfer.submitted && !['failed', 'cancelled'].includes(creativeTransfer.status)))" x-bind:aria-busy="pendingAction === 'requestConfirmation'" x-bind:data-show-progress="slowAction && pendingAction === 'requestConfirmation'" data-ad-review-action><span class="ad-icon" aria-hidden="true"><x-ui-icon name="send-01" type="line" /></span>{{ __('business/ads.builder.' . ($upsertType === 'create' ? 'submit_review' : 'save_changes')) }}</button>
        </div>
    @endif
</footer>
