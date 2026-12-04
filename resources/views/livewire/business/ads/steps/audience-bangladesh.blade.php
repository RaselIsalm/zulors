<div class="ad-budget-layout">
    <div class="ad-budget-controls">
        @if($adData->billing_policy_version === null && (float) $adData->total_budget > 0)
            <p class="ad-help">This draft had a total budget of USD {{ number_format($adData->total_budget, 2) }}. Set a daily budget and duration to update it.</p>
        @endif
        <div class="ad-field-grid">
            <x-form.text-input labelIcon="wallet-03" labelIconType="line" name="formData.daily_budget" wire:model="formData.daily_budget" labelText="Daily budget (USD)" inputType="number" :isReadonly="$upsertType === 'edit'" step="0.01" min="{{ config('ads.bangladesh.min_daily') }}" max="{{ config('ads.bangladesh.max_daily') }}" />
            <x-form.text-input labelIcon="calendar-01" labelIconType="line" name="formData.duration_days" wire:model="formData.duration_days" labelText="Duration (days)" inputType="number" :isReadonly="$upsertType === 'edit'" min="1" max="{{ config('ads.bangladesh.max_days') }}" />
        </div>
        <div class="ad-field-grid">
            <div>
                <p class="ad-field-label"><x-ads.icon name="pin-02" type="line" />Location</p>
                <p class="ad-budget-fixed"><span lang="bn">🇧🇩</span> Bangladesh <small>Fixed</small></p>
            </div>
            <div>
                <p class="ad-field-label"><x-ads.icon name="coins-stacked-01" type="line" />Cost per qualified view</p>
                <p class="ad-budget-fixed">USD {{ number_format($fixedRateCents / 100, 2) }} <small>Fixed</small></p>
            </div>
        </div>
        <x-ads.picker field="target_category" :value="$formData['target_category']" :label="__('business/ads.form.target_category')" icon="users-01"
            :options="['' => 'Broad audience'] + array_intersect_key(__('business/ads.form.target_categories'), array_flip(\App\Services\Ad\AdInterestCatalog::CATEGORY_KEYS))" />
        <div x-data="adInterestSearch(@js(app(\App\Services\Ad\AdInterestCatalog::class)->suggestions()), {{ \App\Services\Ad\AdInterestCatalog::MAX_SELECTED }}, @js(\App\Services\Ad\AdInterestCatalog::SIGNAL_ALIASES))">
            <label for="ad-interest-search" class="ad-field-label"><x-ads.icon name="tag-03" type="line" />{{ __('business/ads.form.detailed_targeting') }}</label>
            <input id="ad-interest-search" x-ref="interestSearch" class="ad-interest-search" type="search" x-model="query" maxlength="80" autocomplete="off"
                placeholder="Search interests / আগ্রহ খুঁজুন" aria-describedby="ad-interest-help" role="combobox" aria-controls="ad-interest-results"
                x-bind:aria-expanded="showResults" x-bind:aria-activedescendant="showResults && active >= 0 ? 'ad-interest-option-' + active : null"
                x-on:input="open = true; active = -1" x-on:focus="open = true" x-on:click.outside="open = false"
                x-on:keydown.down.prevent="move(1)" x-on:keydown.up.prevent="move(-1)" x-on:keydown.enter.prevent="if (showResults) choose(results[Math.max(0, active)]?.[0])"
                x-on:keydown.escape.stop="open = false" x-on:keydown.tab="open = false">
            <div id="ad-interest-results" class="ad-interest-results" x-show="showResults" x-cloak role="listbox" aria-label="Interest suggestions" x-on:mousedown.prevent>
                <template x-for="(entry, index) in results" x-bind:key="entry[0]">
                    <button type="button" role="option" tabindex="-1" x-bind:id="'ad-interest-option-' + index" x-bind:aria-selected="active === index" x-on:click="choose(entry[0])">
                        <span x-text="entry[1][0]"></span><small lang="bn" x-text="entry[1][1]"></small>
                    </button>
                </template>
                <p x-show="results.length === 0" class="ad-help" role="status">No matching interests.</p>
            </div>
            <div class="ad-chips">
                <template x-for="key in selected" x-bind:key="key">
                    <span><span x-text="catalog[key]?.[0] ?? key"></span>
                        <button type="button" x-bind:aria-label="'Remove ' + (catalog[key]?.[0] ?? key)" x-on:click="remove(key)">
                            <x-ads.icon name="x-close" type="line" />
                        </button>
                    </span>
                </template>
            </div>
            <p id="ad-interest-help" class="ad-help">Choose up to 10 interests. Category and interests help prioritize relevant people in Bangladesh. Leave both empty to reach a broad audience.</p>
            <p x-show="selected.length >= limit" class="ad-help" role="status">10 interests selected.</p>
            <x-ads.error field="targetTopicChips" /><x-ads.error field="targetTopicChips.*" />
        </div>
    </div>
    @include('livewire.business.ads.steps.budget-summary')
</div>
