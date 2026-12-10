<footer class="ad-action-footer">
    <div id="campaign-review-issue" class="ad-notice" x-show="campaignReviewIssue" x-cloak>
        <p role="status" x-text="campaignReviewIssue"></p>
        <ul x-show="unfinishedCreatives.length">
            <template x-for="row in unfinishedCreatives" :key="row.id">
                <li x-text="[row.name, row.statusText].filter(Boolean).join(' · ')"></li>
            </template>
        </ul>
        <div class="ad-footer-buttons" x-show="campaignReviewIssueKind === 'reels'" x-cloak>
            <button type="button" class="ad-button ad-primary" x-show="canRemoveReelsPlacement" x-on:click="removeReelsPlacement()">{{ __('business/ads.builder.continue_without_reels') }}</button>
            <button type="button" class="ad-button" x-on:click="goToSection(1)">{{ __('business/ads.builder.edit_placements') }}</button>
            <button type="button" class="ad-button" x-on:click="goToSection(2)">{{ __('business/ads.builder.add_video') }}</button>
        </div>
        <button type="button" class="ad-button" x-show="campaignReviewIssueKind === 'creative'" x-on:click="goToSection(2)">{{ __('Edit Creative') }}</button>
    </div>
    <p class="ad-notice" role="status" x-show="creativeTransfer.id && ['uploading', 'processing'].includes(creativeTransfer.status)" x-cloak>{{ __('business/ads.builder.creative_review_pending') }}</p>
    <div><p class="ad-help">{{ __('business/ads.builder.' . ($upsertType === 'create' ? ($fixedViewBudget ? 'approval_help_fixed_view' : 'approval_help') : 'edit_help')) }}</p><a class="ad-policy-link" href="{{ asset(config('ads.document_links.advertising_guide')) }}" target="_blank" rel="noopener">{{ __('business/ads.form.tos_agreement_link') }}</a></div>
    @if($confirming)
        <div class="ad-confirmation" x-show="reviewReady" x-cloak tabindex="-1" role="group" aria-labelledby="ad-confirmation-title">
            <div class="ad-section-heading">
                <x-ads.icon name="check-circle" type="line" class="ad-section-icon" />
                <div>
                    <h2 id="ad-confirmation-title">{{ __('business/ads.builder.confirm_title') }}</h2>
                    <p>{{ __('business/ads.builder.confirm_help') }}</p>
                </div>
            </div>
            <div class="ad-footer-buttons">
                <button type="button" class="ad-button" x-on:click="act('cancelConfirmation')" x-bind:disabled="Boolean(pendingAction)" x-bind:aria-busy="pendingAction === 'cancelConfirmation'" x-bind:data-show-progress="slowAction && pendingAction === 'cancelConfirmation'"><x-ads.icon name="x-close" type="line" />{{ __('business/ads.form.cancel_button') }}</button>
                <button type="button" class="ad-button ad-primary" x-on:click="act('confirmSave')" x-bind:disabled="Boolean(pendingAction)" x-bind:aria-busy="pendingAction === 'confirmSave'" x-bind:data-show-progress="slowAction && pendingAction === 'confirmSave'"><span class="ad-icon" aria-hidden="true"><x-ads.icon name="send-01" type="line" /></span>{{ $upsertType === 'create' ? __('business/ads.review.confirm_submission') : __('business/ads.builder.confirm_save') }}</button>
            </div>
        </div>
    @endif
        <div class="ad-footer-buttons" x-show="!reviewReady">
            <button type="button" class="ad-button ad-primary" x-on:click="act('requestConfirmation')" x-bind:disabled="Boolean(pendingAction || saving || conflict || uploadNeedsPage || campaignReviewIssue || creativeTransfer.published || (creativeTransfer.submitted && !['failed', 'cancelled'].includes(creativeTransfer.status)))" x-bind:aria-describedby="campaignReviewIssue ? 'campaign-review-issue' : null" x-bind:aria-busy="pendingAction === 'requestConfirmation'" x-bind:data-show-progress="slowAction && pendingAction === 'requestConfirmation'" data-ad-review-action><span class="ad-icon" aria-hidden="true"><x-ui-icon name="send-01" type="line" /></span>{{ $revisionId ? __('business/ads.review.submit_updates') : ($upsertType === 'create' ? __('business/ads.review.submit') : __('business/ads.builder.save_changes')) }}</button>
        </div>
</footer>
