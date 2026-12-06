<div wire:ignore x-data="campaignMediaLibrary(@js([
    'endpoint' => route('business.ads.media-library'), 'account' => $adData->user_id,
    'limits' => ['image' => $imageLimit, 'video' => min($videoLimit, config('ads.ad.validation.video.max', 51200) * 1024)],
    'messages' => [
        'limit' => __('A batch supports up to 1,000 files.'),
        'invalid' => __('Some files do not meet the campaign media limits.'),
        'failed' => __('Could not reach the media library. Try again.'),
        'keepOpen' => __('Device storage is full or unavailable. Keep this editor open or select unfinished files again later.'),
        'session' => __('Sign in again to continue this batch.'), 'sameFile' => __('Select the original file to resume.'),
    ],
]))" x-show="!$wire.formData.product_mode">
    <button type="button" class="ad-button" x-on:click="open()">{{ __('Media Library') }}</button>
    <dialog x-ref="libraryDialog" class="ad-campaign-library" aria-labelledby="ad-library-title">
        <header class="ad-options">
            <h3 class="ad-field-label" id="ad-library-title">{{ __('Media Library') }}</h3>
            <button type="button" class="ad-button" x-on:click="$refs.libraryDialog.close()">{{ __('Close') }}</button>
        </header>
        <nav class="ad-options" aria-label="{{ __('Media Library') }}">
            <button type="button" class="ad-button" :aria-pressed="String(tab === 'library')" x-on:click="tab = 'library'; loadLibrary()">{{ __('Ready assets') }}</button>
            <button type="button" class="ad-button" :aria-pressed="String(tab === 'batch')" x-on:click="tab = 'batch'">{{ __('Bulk upload') }}</button>
        </nav>
        <p role="alert" class="ad-error" x-show="error" x-text="error"></p>
        <div x-show="tab === 'library'">
            <p class="ad-help" x-show="!library.length">{{ __('Processed media will appear here.') }}</p>
            <ul class="ad-campaign-creative-list">
                <template x-for="item in library" :key="item.id">
                    <li>
                        <div class="ad-campaign-creative-thumb">
                            <img x-show="item.asset.thumbnail_url || item.asset.type === 'image'" :src="item.asset.thumbnail_url || (item.asset.type === 'image' ? item.asset.source_url : null)" loading="lazy" alt="">
                        </div>
                        <div class="ad-campaign-creative-status"><strong x-text="item.name"></strong></div>
                        <button type="button" class="ad-button" x-show="$wire.formData.source_type !== 'post' || item.asset.type === 'video'"
                            :disabled="rows.some(row => row.entry.library_id === item.id)" x-on:click="addLibraryAsset(item)"
                            x-text="rows.some(row => row.entry.library_id === item.id) ? @js(__('Added')) : @js(__('Add to campaign'))"></button>
                    </li>
                </template>
            </ul>
            <div class="ad-options">
                <button type="button" class="ad-button" x-on:click="loadLibrary()">{{ __('First page') }}</button>
                <button type="button" class="ad-button" x-show="nextLibraryCursor" x-on:click="loadLibrary(nextLibraryCursor)">{{ __('Next page') }}</button>
            </div>
        </div>
        <div x-show="tab === 'batch'">
            <div class="ad-options">
                <label class="ad-field-label">{{ __('Upload batch') }}
                    <select :value="batch || ''" :disabled="registering || pendingFiles.length > 0" x-on:change="selectBatch($event.target.value || null)">
                        <option value="">{{ __('New batch') }}</option>
                        <template x-for="entry in batches" :key="entry.id">
                            <option :value="entry.id" :selected="batch === entry.id" x-text="new Date(entry.created_at).toLocaleString() + ' · ' + entry.total"></option>
                        </template>
                    </select>
                </label>
                <button type="button" class="ad-button" x-show="nextHistoryCursor" x-on:click="loadHistory(nextHistoryCursor)">{{ __('Older batches') }}</button>
                <label class="ad-button ad-file-button" x-show="(!batch || batchState === 'open') && !registering && !pendingFiles.length">
                    {{ __('Add images or videos') }}
                    <input type="file" class="sr-only" multiple accept="{{ $imageAccept }},{{ $videoAccept }}" x-on:change="add($event.target)">
                </label>
                <button type="button" class="ad-button" x-show="pendingFiles.length && !registering" x-on:click="retryRegistration()">{{ __('Retry registration') }}</button>
                <button type="button" class="ad-button" x-show="batch && batchState === 'open'" :disabled="registering" x-on:click="setState('paused')">{{ __('Pause batch') }}</button>
                <button type="button" class="ad-button" x-show="batch && batchState === 'paused'" x-on:click="setState('open')">{{ __('Resume batch') }}</button>
                <button type="button" class="ad-button" x-show="batch && batchState !== 'cancelled'" :disabled="registering || pendingFiles.length > 0"
                    x-on:click="if (window.confirm(@js(__('Cancel unfinished uploads in this batch?')))) setState('cancelled')">{{ __('Cancel batch') }}</button>
            </div>
            <p class="ad-help" role="status">
                <span x-show="registering">{{ __('Registering files…') }}</span>
                <span x-show="batch"><span x-text="counts.published || 0"></span> / <span x-text="total"></span> {{ __('ready') }}</span>
                <span x-show="counts.failed"> · <span x-text="counts.failed"></span> {{ __('failed') }}</span>
                <span x-show="batchState === 'paused' && batch"> · {{ __('Paused') }}</span>
                <span x-show="batchState === 'cancelled' && batch"> · {{ __('Cancelled') }}</span>
            </p>
            <ul class="ad-campaign-creative-list">
                <template x-for="item in batchItems" :key="item.id">
                    <li>
                        <div class="ad-campaign-creative-status">
                            <strong x-text="item.name"></strong>
                            <span x-text="progress[item.id]?.error || statusLabels[item.status] || item.status"></span>
                            <progress x-show="progress[item.id]?.percent != null" :value="progress[item.id]?.percent" max="100" aria-label="{{ __('Upload progress') }}"></progress>
                        </div>
                        <label class="ad-button ad-file-button" x-show="batchState === 'open' && ['queued', 'uploading'].includes(item.status) && progress[item.id]?.needsFile">
                            {{ __('Select file again') }}
                            <input type="file" class="sr-only" x-on:change="reselect(item, $event.target)">
                        </label>
                        <button type="button" class="ad-button" x-show="batchState === 'open' && item.status === 'failed' && item.error === 'processing_failed'"
                            x-on:click="retryFailed(item)">{{ __('Retry') }}</button>
                    </li>
                </template>
            </ul>
            <div class="ad-options" x-show="batch">
                <button type="button" class="ad-button" x-on:click="loadBatch(null)">{{ __('First page') }}</button>
                <button type="button" class="ad-button" x-show="nextBatchCursor" x-on:click="loadBatch(nextBatchCursor)">{{ __('Next page') }}</button>
            </div>
        </div>
    </dialog>
</div>
